<?php

namespace Modules\DiscordIntegration\Jobs;

use App\Conversation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Message;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Buttons;
use Modules\DiscordIntegration\Services\Discord;
use Modules\DiscordIntegration\Services\Formatter;
use Modules\DiscordIntegration\Services\Outbox;
use Modules\DiscordIntegration\Services\Pings;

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

    protected $warning = '';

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
            if ($this->warning) {
                $channel->noteError($this->warning);
            }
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

            $extras = Pings::forThread($conversation, $channel, $message->thread);
            if (!Message::where('conversation_id', $conversation->id)->where('parts_sent', '>', 0)->exists()) {
                // This message starts the thread.
                $extras['components'] = array_merge(Buttons::statuses(), Participant::owner($conversation) ? Buttons::emailReplies() : []);
            }
            foreach (Formatter::parts($message->thread, $conversation) as $i => $part) {
                if ($i < $message->parts_sent) {
                    continue;
                }
                if ($i === 0) {
                    $part += $extras;
                }
                try {
                    $this->post($discord, $conversation, $channel, $part, 'fs-'.$message->id.'-'.$i);
                } catch (DiscordException $e) {
                    if (!in_array($e->getCode(), [400, 413], true)) {
                        throw $e;
                    }
                    if (isset($part['files'])) {
                        $names = array_column($part['files'], 'file_name');
                        $this->post($discord, $conversation, $channel, ['content' => Formatter::missingFiles($names)], 'fs-'.$message->id.'-'.$i.'-x');
                        $message->update(['parts_sent' => $i + 1]);
                        continue;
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

        if (count($messages)) {
            // A new message reopens an archived thread, and may have changed the ticket's status.
            UpdateThread::refresh($conversation);
        }
    }

    protected function post(Discord $discord, $conversation, $channel, array $part, $key)
    {
        $files = $part['files'] ?? [];
        unset($part['files']);
        $ticket = $this->ticket($discord, $conversation, $channel);
        try {
            $discord->post($ticket->discord_thread_id, $part, $key, $files);
        } catch (DiscordException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            // Someone deleted the thread in Discord, so start a new one.
            $ticket->delete();
            $ticket = $this->ticket($discord, $conversation, $channel);
            $discord->post($ticket->discord_thread_id, $part, $key, $files);
        }
    }

    protected function ticket(Discord $discord, $conversation, $channel)
    {
        $keys = ['conversation_id' => $conversation->id, 'channel_id' => $channel->channel_id];
        $ticket = Ticket::where($keys)->first();
        if ($ticket) {
            $this->addCustomers($discord, $conversation, $ticket);

            return $ticket;
        }

        $name = Formatter::threadName($conversation);
        $thread = $discord->createPrivateThread($channel->channel_id, $name);
        $ticket = Ticket::create($keys + ['discord_thread_id' => $thread['id'], 'last_message_id' => $thread['id'], 'thread_name' => $name]);
        $this->addStaff($discord, $conversation, $ticket);
        $this->addCustomers($discord, $conversation, $ticket);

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

    /**
     * Add the customers of a ticket that was opened from Discord, if they aren't in the thread yet.
     */
    protected function addCustomers(Discord $discord, $conversation, $ticket)
    {
        foreach (Participant::where('conversation_id', $conversation->id)->get() as $participant) {
            if ($participant->discord_thread_id === $ticket->discord_thread_id) {
                continue;
            }
            try {
                $discord->addToThread($ticket->discord_thread_id, $participant->discord_id);
            } catch (DiscordException $e) {
                if ($e->isTemporary()) {
                    throw $e;
                }
                // They can't see the thread, so email is the only way left to reach them.
                $participant->email_replies = true;
                $this->warning = __('The customer of ticket #:number could not be added to its thread, so replies are emailed to them. Check that customers can view the channel.', ['number' => $conversation->number]);
                \Helper::logException($e, '[Discord Integration] Could not add a customer to a thread: ');
            }
            $participant->discord_thread_id = $ticket->discord_thread_id;
            $participant->save();
        }
    }
}
