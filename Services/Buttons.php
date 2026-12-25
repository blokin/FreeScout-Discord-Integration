<?php

namespace Modules\DiscordIntegration\Services;

/**
 * The buttons that the bot adds to its messages.
 */
class Buttons
{
    const ROW = 1;
    const BUTTON = 2;

    const BLUE = 1;
    const GRAY = 2;

    // Discord sends these back when someone presses a button or submits the form.
    const OPEN_TICKET = 'ticket.open';
    const RESEND_EMAIL = 'ticket.resend';
    const EMAIL_REPLIES = 'ticket.email';

    public static function openTicket($mailbox_id)
    {
        return self::row(['style' => self::BLUE, 'label' => __('Open a ticket'), 'custom_id' => self::OPEN_TICKET.':'.$mailbox_id]);
    }

    public static function resendEmail($request_id)
    {
        return self::row(['style' => self::GRAY, 'label' => __('Send the email again'), 'custom_id' => self::RESEND_EMAIL.':'.$request_id]);
    }

    public static function emailReplies()
    {
        return self::row(['style' => self::GRAY, 'label' => __('Turn email replies on or off'), 'custom_id' => self::EMAIL_REPLIES]);
    }

    public static function row(array $button)
    {
        return [['type' => self::ROW, 'components' => [['type' => self::BUTTON] + $button]]];
    }
}
