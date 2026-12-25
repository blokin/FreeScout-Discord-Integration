<?php

namespace Modules\DiscordIntegration\Entities;

use Illuminate\Database\Eloquent\Model;

/**
 * The Discord channel that a mailbox is mapped to.
 */
class Channel extends Model
{
    protected $table = 'discordintegration_channels';

    protected $fillable = ['mailbox_id', 'guild_id', 'channel_id', 'channel_name', 'enabled'];

    protected $casts = ['enabled' => 'boolean'];

    public static function forMailbox($mailbox_id)
    {
        return self::where('mailbox_id', $mailbox_id)->first();
    }
}
