<?php

namespace Modules\DiscordIntegration\Entities;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * The Discord channel that a mailbox is mapped to.
 */
class Channel extends Model
{
    protected $table = 'discordintegration_channels';

    protected $fillable = ['mailbox_id', 'guild_id', 'channel_id', 'channel_name', 'enabled', 'ping_role_id', 'ping_role_name', 'delete_after_days'];

    protected $casts = ['enabled' => 'boolean'];

    protected $dates = ['last_error_at'];

    /**
     * Remember why sending failed, so that the mailbox's Discord page can show it.
     */
    public function noteError($error)
    {
        $this->last_error = mb_substr($error, 0, 191);
        $this->last_error_at = Carbon::now();
        $this->save();
    }

    public function clearError()
    {
        if ($this->last_error !== null) {
            $this->last_error = null;
            $this->last_error_at = null;
            $this->save();
        }
    }

    public static function forMailbox($mailbox_id)
    {
        return self::where('mailbox_id', $mailbox_id)->first();
    }
}
