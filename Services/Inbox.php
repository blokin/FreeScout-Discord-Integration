<?php

namespace Modules\DiscordIntegration\Services;

use App\Conversation;
use App\Events\ConversationStatusChanged;
use App\Mailbox;
use App\Subscription;
use App\Thread;
use Illuminate\Http\UploadedFile;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Jobs\UpdateThread;

/**
 * Adds messages written in Discord threads to their FreeScout tickets.
 */
class Inbox
{
    // It runs every minute, so stop early rather than overlap.
    const MAX_SECONDS = 45;
    // How long to wait before telling the same person again that their messages are not sent.
    const NOTICE_MINUTES = 60;

    const SENT_EMOJI = '✅';

    // Discord message types that people write. The others are notices, such as "added someone to the thread".
    const WRITTEN_TYPES = [0, 19];

    protected $discord;

    public function __construct(Discord $discord)
    {
        $this->discord = $discord;
    }

    public function sync()
    {
        if (!Settings::hasBot()) {
            return;
        }
        $deadline = time() + self::MAX_SECONDS;

        foreach (Channel::where('enabled', true)->get()->groupBy('guild_id') as $guild_id => $channels) {
            try {
                // One request shows which threads have something new.
                $newest = array_column($this->discord->activeThreads($guild_id), 'last_message_id', 'id');
            } catch (DiscordException $e) {
                foreach ($channels as $channel) {
                    $this->noteError($channel, $e);
                }
                if ($e->retry_after) {
                    return;
                }
                continue;
            }

            $channels = $channels->keyBy('channel_id');
            $tickets = Ticket::whereIn('channel_id', $channels->keys())->whereIn('discord_thread_id', array_keys($newest))->get();
            foreach ($tickets as $ticket) {
                if (time() >= $deadline) {
                    return;
                }
                try {
                    $this->syncTicket($ticket, $newest[$ticket->discord_thread_id]);
                } catch (DiscordException $e) {
                    $this->noteError($channels[$ticket->channel_id], $e);
                    if ($e->retry_after) {
                        return;
                    }
                } catch (\Throwable $e) {
                    // One broken ticket must not hold up the others.
                    \Helper::logException($e, '[Discord Integration] Ticket '.$ticket->conversation_id.': ');
                    $channels[$ticket->channel_id]->noteError($e->getMessage());
                }
            }
        }
    }

    protected function noteError($channel, DiscordException $e)
    {
        // Temporary errors fix themselves, and the next run continues where this one stopped.
        if (!$e->isTemporary()) {
            $channel->noteError($e->getMessage());
        }
    }

    protected function syncTicket($ticket, $newest_id)
    {
        if ($ticket->last_message_id === null) {
            $ticket->update(['last_message_id' => $newest_id ?: $ticket->discord_thread_id]);

            return;
        }

        // Discord IDs grow over time, so newer messages have higher ones.
        if ((int) $newest_id > (int) $ticket->last_message_id) {
            $this->catchUp($ticket);
            if ((int) $newest_id > (int) $ticket->last_message_id) {
                // The newest message was deleted.
                $ticket->update(['last_message_id' => $newest_id]);
            }
        }
    }

    /**
     * Read everything new in a ticket's thread.
     */
    public function catchUp($ticket)
    {
        if ($ticket->last_message_id === null) {
            return;
        }

        $from_customer = $from_people = false;
        do {
            $messages = $this->discord->messagesAfter($ticket->discord_thread_id, $ticket->last_message_id);
            foreach ($messages as $message) {
                $from_customer = $this->receive($ticket, $message) || $from_customer;
                $from_people = $from_people || self::isWritten($message);
                $ticket->last_message_id = $message['id'];
                $ticket->syncOriginal();
            }
        } while (count($messages) === Discord::PAGE);

        if ($from_customer) {
            $this->pingStaff($ticket);
        }
        if ($from_people) {
            // The ticket's status may have changed, and writing in an archived thread reopens it.
            UpdateThread::dispatch($ticket->conversation_id)->onQueue('default');
        }
    }

    /**
     * Whether a person wrote the message, not a bot or Discord itself.
     */
    protected static function isWritten(array $message)
    {
        return in_array($message['type'], self::WRITTEN_TYPES, true)
            && empty($message['author']['bot'])
            && empty($message['webhook_id']);
    }

    /**
     * @return bool Whether a customer's message was added
     */
    protected function receive($ticket, array $message)
    {
        if (!self::isWritten($message)) {
            $this->markHandled($ticket, $message);

            return false;
        }

        $conversation = Conversation::find($ticket->conversation_id);
        // Staff can open tickets too, and are the customer there.
        $participant = Participant::forPerson($ticket->conversation_id, $message['author']['id']);
        $user = $participant ? null : Account::findActiveUser($message['author']['id']);
        $text = trim((string) $message['content']);

        if ($text === '' && empty($message['attachments']) && !$this->discord->canReadMessages()) {
            // Leave the message for later, so that nothing is lost.
            throw new DiscordException(__('Turn on Message Content Intent on the Bot page of the Discord Developer Portal. Without it, the bot cannot read messages.'), 403);
        }

        $problem = $this->problem($conversation, $participant, $user, $text === '' && empty($message['attachments']));
        list($files, $missing) = $problem ? [[], []] : $this->download($message['attachments'] ?? []);
        if (!$problem && $text === '' && !$files) {
            $problem = Formatter::missingFiles($missing);
        }
        $html = $text === '' ? e(__('(attachment)')) : Formatter::toHtml($message);
        $added = $this->markHandled($ticket, $message, function () use ($problem, $conversation, $participant, $user, $html, $files) {
            if ($problem) {
                return;
            }
            if ($participant) {
                $this->addCustomerReply($conversation, $participant, $html, $files);
            } else {
                $this->addStaffReply($conversation, $user, $html, $files);
            }
        });

        self::remove($files);

        if (!$added) {
            return false;
        }
        // FreeScout only does this by itself for web requests and emails. It notifies staff about the message.
        Subscription::processEvents();
        if (!$problem) {
            $this->tryTo(function () use ($ticket, $message) {
                $this->discord->react($ticket->discord_thread_id, $message['id'], self::SENT_EMOJI);
            });
            if ($missing) {
                $this->explain($ticket, $message, Formatter::missingFiles($missing));
            }

            return (bool) $participant;
        }

        $key = 'discordintegration.notice.'.md5($ticket->id.$message['author']['id'].$problem);
        if (\Cache::add($key, 1, now()->addMinutes(self::NOTICE_MINUTES))) {
            $this->explain($ticket, $message, $problem);
        }

        return false;
    }

    /**
     * Why a message can't be sent, or an empty string.
     */
    protected function problem($conversation, $participant, $user, $is_empty)
    {
        if (!$participant && !$user) {
            return __('Your messages here are not sent to FreeScout, because your Discord account is not linked to it. Staff can link their account here: :url', ['url' => route('discordintegration.account')]);
        }
        // FreeScout brings a deleted ticket back when its customer writes again.
        if (!$conversation || (!$participant && !$conversation->isPublished())) {
            return __('This was not sent, because the ticket was deleted in FreeScout.');
        }
        if ($user && !$conversation->mailbox->userHasAccess($user->id, $user)) {
            return __('Your messages here are not sent, because your FreeScout account does not have access to this mailbox.');
        }
        if ($is_empty) {
            return __('This was not sent, because only text and files work here.');
        }

        return '';
    }

    /**
     * Download a message's files. Files that are too large for an email are left out.
     *
     * @return array [files, names of the files that are missing]
     */
    protected function download(array $attachments)
    {
        $files = $missing = [];
        $space = (int) config('app.max_message_size') * 1024 * 1024;
        foreach ($attachments as $attachment) {
            if ($attachment['size'] > $space) {
                $missing[] = $attachment['filename'];
                continue;
            }
            $path = tempnam(sys_get_temp_dir(), 'discord');
            try {
                $this->discord->download($attachment['url'], $path);
            } catch (DiscordException $e) {
                @unlink($path);
                if ($e->isTemporary()) {
                    // The next run tries the whole message again.
                    self::remove($files);
                    throw $e;
                }
                $missing[] = $attachment['filename'];
                continue;
            }
            $files[] = new UploadedFile($path, $attachment['filename'], null, null, true);
            $space -= $attachment['size'];
        }

        return [$files, $missing];
    }

    protected static function remove(array $files)
    {
        foreach ($files as $file) {
            @unlink($file->getPathname());
        }
    }

    /**
     * Remember that a message was handled, together with the changes it causes. Either both are saved or neither,
     * so a crash can't add a message twice or lose it.
     *
     * @return bool False if another run already handled the message
     */
    protected function markHandled($ticket, array $message, ?\Closure $changes = null)
    {
        try {
            return \DB::transaction(function () use ($ticket, $message, $changes) {
                $current = Ticket::lockForUpdate()->find($ticket->id);
                if (!$current || (int) $current->last_message_id >= (int) $message['id']) {
                    return false;
                }
                if ($changes) {
                    $changes();
                }
                $current->update(['last_message_id' => $message['id']]);

                return true;
            });
        } catch (\Throwable $e) {
            // Don't notify staff about a message that was not saved.
            Subscription::$occurred_events = [];
            throw $e;
        }
    }

    /**
     * Reply as a staff member. This follows the mailbox's defaults, as if they had clicked Send Reply in FreeScout.
     */
    protected function addStaffReply($conversation, $user, $html, array $files)
    {
        $mailbox = $conversation->mailbox;

        $take = (int) $mailbox->ticket_assignee === Mailbox::TICKET_ASSIGNEE_REPLYING
            || ((int) $mailbox->ticket_assignee === Mailbox::TICKET_ASSIGNEE_REPLYING_UNASSIGNED && !$conversation->user_id);
        if ($take && $conversation->user_id != $user->id) {
            $conversation->changeUser($user->id, $user);
        }

        $old_status = (int) $conversation->status;
        $new_status = (int) $mailbox->ticket_status ?: $old_status;
        if ($new_status !== $old_status && $new_status === Conversation::STATUS_CLOSED) {
            $conversation->closed_by_user_id = $user->id;
            $conversation->closed_at = date('Y-m-d H:i:s');
        }

        $thread = Outbox::addFromDiscord(function () use ($conversation, $user, $html, $files, $new_status) {
            return Thread::createExtended([
                'type'               => Thread::TYPE_MESSAGE,
                'created_by_user_id' => $user->id,
                'body'               => $html,
                'status'             => $new_status,
                'cc'                 => $conversation->getCcArray(),
                'bcc'                => $conversation->getBccArray(),
                'attachments'        => $files,
                'has_attachments'    => $conversation->has_attachments,
            ], $conversation, $conversation->customer);
        });

        // Reply to the address the customer wrote from, which may not be their main one.
        if ($conversation->customer_email) {
            $thread->setTo($conversation->customer_email);
        }
        $thread->has_attachments = (bool) $files;
        $thread->status = $new_status;
        $thread->save();

        if ($new_status !== $old_status) {
            event(new ConversationStatusChanged($conversation));
            \Eventy::action('conversation.status_changed', $conversation, $user, true, $old_status);
        }
    }

    protected function addCustomerReply($conversation, $participant, $html, array $files)
    {
        $email = $conversation->customer_email;
        // Staff can add other customers, who don't take the ticket over.
        $is_owner = $participant->customer_id == $conversation->customer_id;
        $thread = Outbox::addFromDiscord(function () use ($conversation, $participant, $html, $files, $is_owner) {
            return Thread::createExtended([
                'type'            => Thread::TYPE_CUSTOMER,
                'body'            => $html,
                // Customers can't take their own ticket out of the spam folder.
                'status'          => $conversation->isSpam() ? Conversation::STATUS_SPAM : Conversation::STATUS_ACTIVE,
                'cc'              => $conversation->getCcArray(),
                'attachments'     => $files,
                'has_attachments' => $conversation->has_attachments,
            ], $conversation, $participant->customer, $is_owner);
        });
        $thread->has_attachments = (bool) $files;
        $thread->status = $conversation->status;
        $thread->save();

        // FreeScout switches to the customer's main address, but they may use another one here.
        $conversation->customer_email = $email;
        $conversation->updateFolder();
        $conversation->save();
    }

    /**
     * Customers' messages don't notify staff by themselves. One ping covers everything that is new.
     */
    protected function pingStaff($ticket)
    {
        $conversation = Conversation::find($ticket->conversation_id);
        $ping = Pings::staff($conversation, Channel::forMailbox($conversation->mailbox_id) ?: new Channel());
        if ($ping) {
            $this->tryTo(function () use ($ticket, $ping) {
                $this->discord->post($ticket->discord_thread_id, $ping, 'ping-'.$ticket->last_message_id);
            });
        }
    }

    protected function explain($ticket, array $message, $text)
    {
        $this->tryTo(function () use ($ticket, $message, $text) {
            $this->discord->post($ticket->discord_thread_id, [
                'content'           => $text,
                'message_reference' => ['message_id' => $message['id'], 'fail_if_not_exists' => false],
                'allowed_mentions'  => ['parse' => [], 'replied_user' => true],
            ], 'in-'.$message['id']);
        });
    }

    /**
     * For extras that may fail without consequences.
     */
    protected function tryTo(\Closure $callback)
    {
        try {
            $callback();
        } catch (DiscordException $e) {
            \Helper::logException($e, '[Discord Integration] ');
        }
    }
}
