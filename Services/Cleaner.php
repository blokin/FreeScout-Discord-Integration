<?php

namespace Modules\DiscordIntegration\Services;

use App\Conversation;
use Carbon\Carbon;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Message;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;

/**
 * Deletes the Discord threads of tickets that have been closed for a while. The tickets stay in FreeScout.
 */
class Cleaner
{
    // It runs every minute, so a large backlog is spread over several runs.
    const MAX_THREADS = 10;

    protected $discord;
    protected $inbox;

    public function __construct(Discord $discord, Inbox $inbox)
    {
        $this->discord = $discord;
        $this->inbox = $inbox;
    }

    public function clean()
    {
        if (!Settings::hasBot()) {
            return;
        }
        foreach (Channel::where('enabled', true)->whereNotNull('delete_after_days')->get() as $channel) {
            foreach ($this->due($channel) as $ticket) {
                try {
                    $this->deleteThread($ticket, $channel);
                } catch (DiscordException $e) {
                    // Every other thread would most likely fail too. The next run tries again.
                    if (!$e->isTemporary()) {
                        $channel->noteError($e->getMessage());
                    }
                    break;
                } catch (\Throwable $e) {
                    \Helper::logException($e, '[Discord Integration] Ticket '.$ticket->conversation_id.': ');
                }
            }
        }
    }

    protected function due($channel)
    {
        $ids = self::quiet($channel)->select('conversations.id');

        return Ticket::where('channel_id', $channel->channel_id)
            ->whereIn('conversation_id', $ids)
            // These still have to be sent.
            ->whereNotIn('conversation_id', Message::where('status', Message::PENDING)->select('conversation_id'))
            ->orderBy('id')
            ->limit(self::MAX_THREADS)
            ->get();
    }

    /**
     * Closed conversations where nothing happened for the chosen number of days.
     */
    protected static function quiet($channel)
    {
        $before = Carbon::now()->subDays($channel->delete_after_days);
        $query = Conversation::where(function ($query) {
            // The same ones that Discord shows as closed.
            $query->whereIn('status', [Conversation::STATUS_CLOSED, Conversation::STATUS_SPAM])
                ->orWhere('state', Conversation::STATE_DELETED);
        });
        $query->where('created_at', '<', $before);
        // FreeScout doesn't set closed_at every time, but one of these always changes.
        foreach (['closed_at', 'last_reply_at', 'user_updated_at'] as $date) {
            $query->where(function ($query) use ($date, $before) {
                $query->whereNull($date)->orWhere($date, '<', $before);
            });
        }

        return $query;
    }

    protected function deleteThread($ticket, $channel)
    {
        try {
            // Someone may have written there since the last check, which can reopen the ticket.
            $this->inbox->catchUp($ticket);
            if (!self::quiet($channel)->where('id', $ticket->conversation_id)->exists()) {
                return;
            }
            $this->discord->deleteThread($ticket->discord_thread_id);
        } catch (DiscordException $e) {
            // Someone may have deleted it in Discord already.
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }

        // If the ticket is reopened, its next message starts a new thread, with the buttons at the top again.
        $ticket->delete();
        if (!Ticket::where('conversation_id', $ticket->conversation_id)->exists()) {
            Message::where('conversation_id', $ticket->conversation_id)->where('status', '!=', Message::PENDING)->delete();
        }
    }
}
