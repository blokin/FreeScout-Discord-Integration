<?php

namespace Modules\DiscordIntegration\Entities;

use Illuminate\Database\Eloquent\Model;

/**
 * The private Discord thread that belongs to a FreeScout conversation.
 */
class Ticket extends Model
{
    protected $table = 'discordintegration_tickets';

    protected $fillable = ['conversation_id', 'channel_id', 'discord_thread_id'];
}
