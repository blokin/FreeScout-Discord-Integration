<?php

namespace Modules\DiscordIntegration\Services;

use App\Mailbox;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\CustomerAccount;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Entities\TicketRequest;

/**
 * What happens when a customer presses a button or submits the ticket form.
 */
class CustomerInteractions
{
    const BUTTON = 3;

    // Form parts.
    const LABEL = 18;
    const TEXT = 4;
    const SELECT = 3;
    const ONE_LINE = 1;
    const PARAGRAPH = 2;

    protected $desk;

    public function __construct(CustomerDesk $desk)
    {
        $this->desk = $desk;
    }

    public function handle(array $interaction)
    {
        $person = $interaction['member']['user'] ?? $interaction['user'];
        list($action, $id) = array_pad(explode(':', $interaction['data']['custom_id'], 2), 2, '');

        switch ($action) {
            case Buttons::OPEN_TICKET:
                $mailbox = $this->mailbox($id);
                if (!$mailbox) {
                    return Reply::text(__('Sorry, tickets can\'t be opened here right now.'));
                }

                return $interaction['type'] === self::BUTTON
                    ? $this->form($mailbox, $person)
                    : $this->submit($mailbox, $person, self::values($interaction['data']['components']));
            case Buttons::RESEND_EMAIL:
                return $this->resend($id, $person);
            case Buttons::EMAIL_REPLIES:
                return $this->toggleEmails($interaction['channel_id'] ?? '', $person);
        }

        return Reply::text(__('Sorry, this is not supported yet.'));
    }

    protected function mailbox($id)
    {
        $channel = Channel::forMailbox((int) $id);

        return $channel && $channel->enabled ? Mailbox::find($channel->mailbox_id) : null;
    }

    protected function form($mailbox, array $person)
    {
        $fields = [];
        if (!CustomerAccount::forDiscord($person['id'])) {
            $fields[] = self::field(__('Your email address'), __('We will send you a link to confirm it. You only do this once.'), [
                'type' => self::TEXT, 'custom_id' => 'email', 'style' => self::ONE_LINE, 'min_length' => 5, 'max_length' => 191,
            ]);
        }
        $fields[] = self::field(__('Subject'), '', [
            'type' => self::TEXT, 'custom_id' => 'subject', 'style' => self::ONE_LINE, 'max_length' => 100,
        ]);
        $fields[] = self::field(__('How can we help?'), '', [
            'type' => self::TEXT, 'custom_id' => 'body', 'style' => self::PARAGRAPH, 'max_length' => 4000,
        ]);
        $fields[] = self::field(__('Also email me replies?'), __('You can change this later in the ticket.'), [
            'type' => self::SELECT, 'custom_id' => 'email_replies', 'options' => [
                ['label' => __('No, Discord only'), 'value' => '0', 'default' => true],
                ['label' => __('Yes, email me too'), 'value' => '1'],
            ],
        ]);

        return Reply::form(Buttons::OPEN_TICKET.':'.$mailbox->id, __('Open a ticket'), $fields);
    }

    protected function submit($mailbox, array $person, array $values)
    {
        $ticket = [
            'subject'       => trim($values['subject'] ?? ''),
            'body'          => trim($values['body'] ?? ''),
            'email_replies' => ($values['email_replies'] ?? '') === '1',
        ];
        if ($ticket['subject'] === '' || $ticket['body'] === '') {
            return Reply::text(__('Please fill in the subject and your message.'));
        }

        $account = CustomerAccount::forDiscord($person['id']);
        if ($account && $account->customer) {
            return Reply::text($this->desk->open($mailbox, $account, $ticket)
                ? __('Your ticket is open. You will be added to its private thread in a moment.')
                : __('You have opened a lot of tickets. Please try again in an hour.'));
        }

        $email = CustomerDesk::cleanEmail($values['email'] ?? '');
        if (!$email) {
            return Reply::text(__('That email address does not look right. Please try again.'));
        }
        $request = $this->desk->request($mailbox, $person['id'], $person['username'], $email, $ticket);
        if (!$request) {
            return Reply::text(__('There were too many requests. Please try again tomorrow.'));
        }

        return Reply::text(
            __('Almost done. Check your email and open the link we sent you within 24 hours. Your ticket opens after that. If you can\'t find the email, look in your spam folder.'),
            Buttons::resendEmail($request->id)
        );
    }

    protected function resend($id, array $person)
    {
        $request = TicketRequest::where('discord_id', $person['id'])->where('expires_at', '>', now())->find((int) $id);
        if (!$request) {
            return Reply::text(__('This request has expired or was already confirmed.'));
        }

        return Reply::text($this->desk->resend($request)
            ? __('We sent the email again.')
            : __('We can\'t send it again right now. Wait a minute, or open a new ticket if the email address was wrong.'));
    }

    protected function toggleEmails($discord_thread_id, array $person)
    {
        $ticket = Ticket::where('discord_thread_id', $discord_thread_id)->first();
        $participant = $ticket ? Participant::forPerson($ticket->conversation_id, $person['id']) : null;
        if (!$participant) {
            return Reply::text(__('Only the customer who opened this ticket can change this.'));
        }

        $participant->update(['email_replies' => !$participant->email_replies]);

        return Reply::text($participant->email_replies
            ? __('You will now also get replies by email.')
            : __('You will no longer get replies by email, only here.'));
    }

    protected static function field($label, $description, array $component)
    {
        return array_filter(['type' => self::LABEL, 'label' => $label, 'description' => $description]) + ['component' => $component];
    }

    /**
     * @return array [field ID => value]
     */
    protected static function values(array $components)
    {
        $values = [];
        foreach ($components as $component) {
            $field = $component['component'] ?? [];
            if (isset($field['custom_id'])) {
                $values[$field['custom_id']] = (string) ($field['value'] ?? $field['values'][0] ?? '');
            }
        }

        return $values;
    }
}
