<?php

namespace Modules\DiscordIntegration\Jobs;

use App\Conversation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Discord;
use Modules\DiscordIntegration\Services\Formatter;
use Modules\DiscordIntegration\Services\Inbox;

/**
 * Makes a ticket's Discord thread match the ticket: its status and subject in the name, and archived when closed.
 */
class UpdateThread implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 30;
    public $timeout = 120;

    public $conversation_id;

    public function __construct($conversation_id)
    {
        $this->conversation_id = $conversation_id;
    }

    public static function refresh($conversation)
    {
        if (Ticket::where('conversation_id', $conversation->id)->exists()) {
            self::dispatch($conversation->id)->onQueue('default');
        }
    }

    public function handle(Discord $discord, Inbox $inbox)
    {
        $conversation = Conversation::find($this->conversation_id);
        $channel = $conversation ? Channel::forMailbox($conversation->mailbox_id) : null;
        if (!$channel || !$channel->enabled) {
            return;
        }
        $ticket = Ticket::where('conversation_id', $conversation->id)->where('channel_id', $channel->channel_id)->first();
        if (!$ticket) {
            return;
        }

        try {
            $wait = $this->update($discord, $inbox, $conversation, $ticket);
        } catch (DiscordException $e) {
            if ($e->getCode() === 404) {
                // The thread was deleted. The next message starts a new one.
                return;
            }
            if (!$e->isTemporary()) {
                $channel->noteError($e->getMessage());

                return;
            }
            $wait = $e->retry_after ?: min(3600, 30 * 2 ** min($this->attempts(), 7));
        }

        if ($wait && $this->job) {
            $this->release($wait);
        }
    }

    /**
     * @return int Seconds until the thread can be renamed, or 0 if everything is done
     */
    protected function update(Discord $discord, Inbox $inbox, $conversation, $ticket)
    {
        if (Formatter::isClosed($conversation)) {
            // Archived threads are not checked for new messages, so read the last ones now. One may reopen the ticket.
            $inbox->catchUp($ticket);
            $conversation = $conversation->fresh();
        }
        $closed = Formatter::isClosed($conversation);

        if (!$closed && $ticket->archived) {
            $discord->updateThread($ticket->discord_thread_id, ['archived' => false]);
            $ticket->update(['archived' => false]);
        }

        $wait = 0;
        $name = Formatter::threadName($conversation);
        if ($ticket->thread_name !== $name) {
            try {
                // An archived thread can't be renamed.
                $discord->updateThread($ticket->discord_thread_id, ['archived' => false, 'name' => $name]);
                $ticket->update(['thread_name' => $name]);
            } catch (DiscordException $e) {
                if (!$e->retry_after) {
                    throw $e;
                }
                // Discord allows about two renames in ten minutes. Archive the thread now, and rename it later.
                $wait = $e->retry_after;
            }
        }

        if ($closed) {
            // Repeat this even if we archived it before, because any new message reopens a thread.
            $discord->updateThread($ticket->discord_thread_id, ['archived' => true]);
            $ticket->update(['archived' => true]);
        }

        return $wait;
    }
}
