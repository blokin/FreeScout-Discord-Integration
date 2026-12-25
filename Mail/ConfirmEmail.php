<?php

namespace Modules\DiscordIntegration\Mail;

use Illuminate\Mail\Mailable;

/**
 * Asks someone to confirm that a Discord account is theirs. It must not contain anything the sender of
 * the request wrote, or it could be used to send spam.
 */
class ConfirmEmail extends Mailable
{
    public $request;

    public function __construct($request)
    {
        $this->request = $request;
    }

    public function build()
    {
        \MailHelper::prepareMailable($this);

        return $this->subject(__('Confirm your support ticket'))
            ->view('discordintegration::emails/confirm', ['ticket_request' => $this->request])
            ->text('discordintegration::emails/confirm_text', ['ticket_request' => $this->request]);
    }
}
