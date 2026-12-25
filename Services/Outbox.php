<?php

namespace Modules\DiscordIntegration\Services;

use App\Conversation;
use App\Thread;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Message;
use Modules\DiscordIntegration\Jobs\SendToDiscord;

/**
 * Queues FreeScout messages for Discord, so that a slow or broken Discord never holds up FreeScout.
 */
class Outbox
{
    protected static $paused = false;

    /**
     * Do something without sending the new FreeScout messages to Discord.
     */
    public static function pause(\Closure $callback)
    {
        self::$paused = true;
        try {
            return $callback();
        } finally {
            self::$paused = false;
        }
    }

    public static function isPaused()
    {
        return self::$paused;
    }

    /**
     * Add a message that came from Discord to FreeScout, without sending it back to Discord.
     *
     * @param \Closure $create Returns the new FreeScout thread
     */
    public static function addFromDiscord(\Closure $create)
    {
        $thread = self::pause($create);
        // FreeScout reports staff replies again later, after the "Undo" period.
        Message::updateOrCreate(['thread_id' => $thread->id], ['conversation_id' => $thread->conversation_id, 'status' => Message::SENT]);

        return $thread;
    }

    public static function add($conversation, $thread)
    {
        if (self::$paused) {
            return;
        }

        $channel = Channel::forMailbox($conversation->mailbox_id);
        if (!$channel || !$channel->enabled || $thread->imported || !self::isAllowed($thread)) {
            return;
        }

        Message::firstOrCreate(['thread_id' => $thread->id], ['conversation_id' => $conversation->id]);
        self::dispatch($conversation->id);
    }

    /**
     * Queue everything in a mailbox that is still waiting.
     */
    public static function retry($mailbox_id)
    {
        $ids = Message::where('status', Message::PENDING)->distinct()->pluck('conversation_id');
        foreach (Conversation::whereIn('id', $ids)->where('mailbox_id', $mailbox_id)->pluck('id') as $id) {
            self::dispatch($id);
        }
    }

    /**
     * Only messages between the customer and staff may reach Discord, where customers can read them.
     */
    public static function isAllowed($thread)
    {
        return in_array((int) $thread->type, [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE], true)
            && (int) $thread->state === Thread::STATE_PUBLISHED;
    }

    protected static function dispatch($conversation_id)
    {
        SendToDiscord::dispatch($conversation_id)->onQueue('default');
    }
}
