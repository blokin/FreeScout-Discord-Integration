<?php

namespace Modules\DiscordIntegration\Services;

use App\Conversation;
use App\Customer;
use App\Email;
use App\Mailbox;
use App\Thread;
use Illuminate\Cache\RateLimiter;
use Modules\DiscordIntegration\Entities\CustomerAccount;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\TicketRequest;
use Modules\DiscordIntegration\Jobs\SendConfirmation;

/**
 * Opens tickets for customers in Discord, once they have confirmed their email address.
 */
class CustomerDesk
{
    const HOUR = 60;
    const DAY = 1440;

    const TICKETS_PER_HOUR = 5;
    // Requests that need an email, per Discord account and per email address.
    const REQUESTS_PER_DAY = 3;
    const EMAILS_PER_REQUEST = 3;

    protected $limiter;

    public function __construct(RateLimiter $limiter)
    {
        $this->limiter = $limiter;
    }

    /**
     * Open a ticket for a customer who confirmed their email address before.
     *
     * @return bool False if they opened too many
     */
    public function open($mailbox, CustomerAccount $account, array $ticket)
    {
        if (!$this->allow('open.'.$account->discord_id, self::TICKETS_PER_HOUR, self::HOUR)) {
            return false;
        }
        $this->create($mailbox, $account, $ticket);

        return true;
    }

    /**
     * Hold a ticket until the customer opens the link in the email.
     *
     * @return TicketRequest|null Null if there were too many requests
     */
    public function request($mailbox, $discord_id, $discord_name, $email, array $ticket)
    {
        if (!$this->allow('request.'.$discord_id, self::REQUESTS_PER_DAY, self::DAY)
            || !$this->allow('request.'.$email, self::REQUESTS_PER_DAY, self::DAY)
        ) {
            return null;
        }

        $request = TicketRequest::create($ticket + [
            'mailbox_id'   => $mailbox->id,
            'discord_id'   => $discord_id,
            'discord_name' => $discord_name,
            'email'        => $email,
            'emails_sent'  => 1,
            'expires_at'   => now()->addHours(TicketRequest::HOURS_VALID),
        ]);
        SendConfirmation::dispatch($request->id)->onQueue('emails');

        return $request;
    }

    /**
     * @return bool False if it can't be sent again
     */
    public function resend(TicketRequest $request)
    {
        if ($request->emails_sent >= self::EMAILS_PER_REQUEST || !$this->allow('resend.'.$request->id, 1, 1)) {
            return false;
        }
        $request->increment('emails_sent');
        SendConfirmation::dispatch($request->id)->onQueue('emails');

        return true;
    }

    /**
     * The customer confirmed the email address, so link it to their Discord account and open the ticket.
     *
     * @return bool False if the request was already used
     */
    public function confirm(TicketRequest $request)
    {
        return \DB::transaction(function () use ($request) {
            $request = TicketRequest::lockForUpdate()->find($request->id);
            if (!$request || !$request->mailbox) {
                return false;
            }

            // This finds the existing customer if there is one.
            $customer = Customer::create($request->email, ['first_name' => $request->discord_name]);
            $account = CustomerAccount::updateOrCreate(['discord_id' => $request->discord_id], [
                'customer_id' => $customer->id,
                'email'       => $request->email,
            ]);
            $this->create($request->mailbox, $account, $request->only(['subject', 'body', 'email_replies']));
            $request->delete();

            return true;
        });
    }

    /**
     * A usable email address, or null.
     */
    public static function cleanEmail($email)
    {
        $email = Email::sanitizeEmail(trim((string) $email));
        // Writing to one of our own mailboxes would open yet another ticket.
        if (!$email || mb_strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL) || Mailbox::where('email', $email)->exists()) {
            return null;
        }

        return $email;
    }

    protected function create($mailbox, CustomerAccount $account, array $ticket)
    {
        \DB::transaction(function () use ($mailbox, $account, $ticket) {
            // Hold back Discord until we have saved who may see the ticket.
            $result = Outbox::pause(function () use ($mailbox, $account, $ticket) {
                return Conversation::create([
                    'type'        => Conversation::TYPE_EMAIL,
                    'subject'     => $ticket['subject'],
                    'mailbox_id'  => $mailbox->id,
                    'source_type' => Conversation::SOURCE_TYPE_API,
                ], [[
                    'type'        => Thread::TYPE_CUSTOMER,
                    'body'        => Formatter::toHtml(['content' => $ticket['body']]),
                    'customer_id' => $account->customer_id,
                ]], $account->customer);
            });

            $conversation = $result['conversation'];
            if ($conversation->customer_email !== $account->email) {
                // They may have confirmed an address that isn't their main one.
                $conversation->customer_email = $account->email;
                $conversation->save();
            }
            Participant::create([
                'conversation_id' => $conversation->id,
                'customer_id'     => $account->customer_id,
                'discord_id'      => $account->discord_id,
                'email_replies'   => $ticket['email_replies'],
            ]);
            Outbox::add($conversation, $result['thread']);
        });
    }

    protected function allow($key, $times, $minutes)
    {
        $key = 'discordintegration.'.$key;
        if ($this->limiter->tooManyAttempts($key, $times, $minutes)) {
            return false;
        }
        $this->limiter->hit($key, $minutes);

        return true;
    }
}
