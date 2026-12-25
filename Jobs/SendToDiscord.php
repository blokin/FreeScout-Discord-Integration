<?php

namespace Modules\DiscordIntegration\Jobs;

use App\Conversation;
use App\Thread;
use App\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Message;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Discord;
use Modules\DiscordIntegration\Services\Formatter;
use Modules\DiscordIntegration\Services\Outbox;

/**
 * Sends a conversation's waiting messages to its private Discord thread, oldest first.
 */
class SendToDiscord implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // About a day of retries, with the delays below.
    public $tries = 30;
    public $timeout = 120;

    public $conversation_id;

    public function __construct($conversation_id)
    {
        $this->conversation_id = $conversation_id;
    }

    public function handle(Discord $discord)
    {
        $conversation = Conversation::find($this->conversation_id);
        $channel = $conversation ? Channel::forMailbox($conversation->mailbox_id) : null;
        if (!$channel || !$channel->enabled || !$conversation->isPublished() || $conversation->isSpam()) {
            return;
        }

        try {
            $this->send($discord, $conversation, $channel);
            $channel->clearError();
        } catch (DiscordException $e) {
            if ($e->retry_after && $this->job) {
                // Discord asked us to slow down, which is normal.
                $this->release($e->retry_after);

                return;
            }

            $channel->noteError($e->getMessage());
            // Anything else needs a person to fix it. The messages stay queued until the mailbox's page is saved.
            if ($e->isTemporary() && $this->job) {
                $this->release(min(3600, 30 * 2 ** min($this->attempts(), 7)));
            }
        }
    }

    protected function send(Discord $discord, $conversation, $channel)
    {
        $messages = Message::where('conversation_id', $conversation->id)
            ->where('status', Message::PENDING)
            ->orderBy('thread_id')
            ->get();

        foreach ($messages as $message) {
            if (!$message->thread || !Outbox::isAllowed($message->thread)) {
                $message->update(['status' => Message::SKIPPED]);
                continue;
            }

            $ping = $this->ping($conversation, $channel, $message->thread);
            foreach (Formatter::parts($message->thread, $conversation) as $i => $part) {
                if ($i < $message->parts_sent) {
                    continue;
                }
                if ($i === 0) {
                    $part += $ping;
                }
                try {
                    $this->post($discord, $conversation, $channel, $part, 'fs-'.$message->id.'-'.$i);
                } catch (DiscordException $e) {
                    if ($e->getCode() !== 400) {
                        throw $e;
                    }
                    // Discord refused this message itself. Skip it, so that it doesn't hold up later ones.
                    \Helper::logException($e, '[Discord Integration] Message '.$message->thread_id.' was refused: ');
                    $message->update(['status' => Message::SKIPPED]);
                    continue 2;
                }
                $message->update(['parts_sent' => $i + 1]);
            }
            $message->update(['status' => Message::SENT]);
        }
    }

    /**
     * The part of a Discord message that pings whoever should look at it.
     */
    protected function ping($conversation, $channel, $thread)
    {
        if ($conversation->user_id) {
            $id = $this->assigneeToPing($conversation, $thread);

            return $id ? ['content' => '<@'.$id.'>', 'allowed_mentions' => ['parse' => [], 'users' => [$id]]] : [];
        }

        $id = $channel->ping_role_id;
        if (!$id || (int) $thread->type !== Thread::TYPE_CUSTOMER) {
            return [];
        }

        return ['content' => '<@&'.$id.'>', 'allowed_mentions' => ['parse' => [], 'roles' => [$id]]];
    }

    /**
     * The Discord ID of the staff member the ticket is assigned to, unless they wrote the message themselves.
     */
    protected function assigneeToPing($conversation, $thread)
    {
        $user = User::find($conversation->user_id);
        // A ping also adds the person to the thread, so they must be allowed to see the ticket.
        if (!$user || !$user->isActive() || !$conversation->mailbox->userHasAccess($user->id, $user)) {
            return null;
        }
        if ((int) $thread->type === Thread::TYPE_MESSAGE && $thread->created_by_user_id == $user->id) {
            return null;
        }
        $account = Account::forUser($user->id);

        return $account ? $account->discord_id : null;
    }

    protected function post(Discord $discord, $conversation, $channel, array $part, $key)
    {
        $ticket = $this->ticket($discord, $conversation, $channel);
        try {
            $discord->post($ticket->discord_thread_id, $part, $key);
        } catch (DiscordException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            // Someone deleted the thread in Discord, so start a new one.
            $ticket->delete();
            $ticket = $this->ticket($discord, $conversation, $channel);
            $discord->post($ticket->discord_thread_id, $part, $key);
        }
    }

    protected function ticket(Discord $discord, $conversation, $channel)
    {
        $keys = ['conversation_id' => $conversation->id, 'channel_id' => $channel->channel_id];
        $ticket = Ticket::where($keys)->first();
        if ($ticket) {
            return $ticket;
        }

        $thread = $discord->createPrivateThread($channel->channel_id, Formatter::threadName($conversation));
        $ticket = Ticket::create($keys + ['discord_thread_id' => $thread['id'], 'last_message_id' => $thread['id']]);
        $this->addStaff($discord, $conversation, $ticket);

        return $ticket;
    }

    /**
     * Add linked staff who can open this mailbox, so that the thread shows up in their channel list.
     */
    protected function addStaff(Discord $discord, $conversation, $ticket)
    {
        $user_ids = $conversation->mailbox->userIdsHavingAccess();
        foreach (Account::whereIn('user_id', $user_ids)->pluck('discord_id') as $discord_id) {
            try {
                $discord->addToThread($ticket->discord_thread_id, $discord_id);
            } catch (DiscordException $e) {
                // They may have left the server or can't see the channel. The ticket matters more.
                \Helper::logException($e, '[Discord Integration] Could not add a staff member to a thread: ');
            }
        }
    }
}
