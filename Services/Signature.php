<?php

namespace Modules\DiscordIntegration\Services;

/**
 * Checks that a request really came from Discord.
 *
 * @see https://docs.discord.com/developers/interactions/overview
 */
class Signature
{
    public static function isValid($body, $timestamp, $signature, $public_key)
    {
        if (!self::isHex($signature, SODIUM_CRYPTO_SIGN_BYTES)
            || !self::isHex($public_key, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)
        ) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached(hex2bin($signature), $timestamp.$body, hex2bin($public_key));
        } catch (\SodiumException $e) {
            return false;
        }
    }

    protected static function isHex($value, $bytes)
    {
        return is_string($value) && strlen($value) === $bytes * 2 && ctype_xdigit($value);
    }
}
