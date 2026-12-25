<?php

namespace Modules\DiscordIntegration\Entities;

use Illuminate\Database\Eloquent\Model;

/**
 * The private Discord thread that belongs to a FreeScout conversation.
 */
class Ticket extends Model
{
    protected $table = 'discordintegration_tickets';

    protected $fillable = ['conversation_id', 'channel_id', 'discord_thread_id', 'last_message_id', 'thread_name', 'archived'];

    protected $casts = ['archived' => 'boolean'];

    /**
     * When a channel is switched off, messages written there until it is switched on again are ignored.
     * Otherwise customers would suddenly get old messages.
     */
    public static function skipUnread($channel_id)
    {
        self::where('channel_id', $channel_id)->update(['last_message_id' => null]);
    }
}
