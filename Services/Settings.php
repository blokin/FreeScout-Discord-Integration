<?php

namespace Modules\DiscordIntegration\Services;

use App\Option;

/**
 * The Discord application's credentials, entered in Manage > Settings > Discord.
 */
class Settings
{
    const SECTION = 'discordintegration';

    public static function all()
    {
        return [
            'discordintegration.application_id' => self::applicationId(),
            'discordintegration.public_key'     => self::publicKey(),
            'discordintegration.bot_token'      => self::botToken(),
            'discordintegration.client_secret'  => self::clientSecret(),
        ];
    }

    public static function applicationId()
    {
        return (string) Option::get('discordintegration.application_id', '');
    }

    public static function publicKey()
    {
        return (string) Option::get('discordintegration.public_key', '');
    }

    public static function botToken()
    {
        return self::secret('discordintegration.bot_token');
    }

    public static function clientSecret()
    {
        return self::secret('discordintegration.client_secret');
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
