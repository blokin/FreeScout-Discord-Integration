<?php

namespace Modules\DiscordIntegration\Services;

/**
 * Answers to commands, buttons and forms.
 */
class Reply
{
    const PONG = 1;
    const MESSAGE = 4;
    const FORM = 9;

    const FLAG_PRIVATE = 64;

    /**
     * A message that only the person who used the command or button sees.
     */
    public static function text($text, array $components = [])
    {
        return response()->json(['type' => self::MESSAGE, 'data' => [
            'content'          => $text,
            'flags'            => self::FLAG_PRIVATE,
            'components'       => $components,
            'allowed_mentions' => ['parse' => []],
        ]]);
    }

    public static function form($id, $title, array $fields)
    {
        return response()->json(['type' => self::FORM, 'data' => [
            'custom_id'  => $id,
            'title'      => $title,
            'components' => $fields,
        ]]);
    }
}
