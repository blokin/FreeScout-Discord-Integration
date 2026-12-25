<?php

namespace Modules\DiscordIntegration\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Modules\DiscordIntegration\Entities\TicketRequest;
use Modules\DiscordIntegration\Mail\ConfirmEmail;

class SendConfirmation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;
    public $timeout = 120;

    public $request_id;

    public function __construct($request_id)
    {
        $this->request_id = $request_id;
    }

    public function handle()
    {
        $request = TicketRequest::find($this->request_id);
        if (!$request || !$request->mailbox) {
            return;
        }

        // Send it the way the mailbox sends its replies.
        \MailHelper::setMailDriver($request->mailbox);
        Mail::to($request->email)->send(new ConfirmEmail($request));
    }
}
