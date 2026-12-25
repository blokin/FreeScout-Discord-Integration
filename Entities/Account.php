<?php

namespace Modules\DiscordIntegration\Entities;

use App\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A FreeScout user's linked Discord account.
 */
class Account extends Model
{
    protected $table = 'discordintegration_accounts';

    protected $fillable = ['user_id', 'discord_id', 'discord_name'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function forUser($user_id)
    {
        return self::where('user_id', $user_id)->first();
    }

    /**
     * The active FreeScout user behind a Discord account, or null.
     * Disabled and deleted users are never returned.
     */
    public static function findActiveUser($discord_id)
    {
        $account = self::where('discord_id', (string) $discord_id)->first();
        $user = $account ? $account->user : null;

        return $user && $user->isActive() ? $user : null;
    }
}
