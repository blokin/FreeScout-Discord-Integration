<?php

namespace Modules\DiscordTickets\Services;

use App\Option;

/**
 * The Discord application's credentials, entered in Manage > Settings > Discord.
 */
class Settings
{
    const SECTION = 'discordtickets';

    public static function all()
    {
        return [
            'discordtickets.application_id' => self::applicationId(),
            'discordtickets.public_key'     => self::publicKey(),
            'discordtickets.bot_token'      => self::botToken(),
            'discordtickets.client_secret'  => self::clientSecret(),
        ];
    }

    public static function applicationId()
    {
        return (string) Option::get('discordtickets.application_id', '');
    }

    public static function publicKey()
    {
        return (string) Option::get('discordtickets.public_key', '');
    }

    public static function botToken()
    {
        return self::secret('discordtickets.bot_token');
    }

    public static function clientSecret()
    {
        return self::secret('discordtickets.client_secret');
    }

    public static function hasBot()
    {
        return self::applicationId() !== '' && self::botToken() !== '';
    }

    public static function hasLogin()
    {
        return self::applicationId() !== '' && self::clientSecret() !== '';
    }

    protected static function secret($name)
    {
        $value = Option::get($name, '');

        return $value ? (string) \Helper::decrypt($value) : '';
    }
}
