<?php

namespace Modules\DiscordIntegration\Services;

use App\Conversation;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\CustomerAccount;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;

/**
 * Commands and buttons that staff use inside a ticket's thread.
 */
class StaffInteractions
{
    const COMMANDS = ['status', 'assign', 'unassign', 'add-customer', 'remove-customer'];

    protected $discord;

    public function __construct(Discord $discord)
    {
        $this->discord = $discord;
    }

    /**
     * @param string $action One of COMMANDS
     * @param string $value  A status, or the ID of the chosen Discord user
     */
    public function handle($action, $value, array $interaction)
    {
        $ticket = Ticket::where('discord_thread_id', $interaction['channel_id'] ?? '')->first();
        $conversation = $ticket ? Conversation::find($ticket->conversation_id) : null;
        if (!$conversation) {
            return Reply::text(__('Use this inside a ticket\'s thread.'));
        }

        // Discord hides the commands from customers, but the account decides who may use them.
        $person_id = $interaction['member']['user']['id'] ?? '';
        $user = Account::findActiveUser($person_id);
        if (!$user || !$conversation->mailbox->userHasAccess($user->id, $user)) {
            return Reply::text(__('Only support staff can do this. If you are staff, type /login to link your account.'));
        }

        switch ($action) {
            case 'status':
                return $this->setStatus($conversation, $user, (int) $value);
            case 'assign':
                return $this->assign($conversation, $user, $value ?: $person_id);
            case 'unassign':
                return $this->unassign($conversation, $user);
            case 'add-customer':
                return $this->addCustomer($ticket, $conversation, $value, $interaction['data']['resolved']['users'][$value] ?? []);
            case 'remove-customer':
                return $this->removeCustomer($ticket, $value);
        }
    }

    protected function setStatus($conversation, $user, $status)
    {
        if (!isset(Formatter::statuses()[$status])) {
            return Reply::text(__('Sorry, this is not supported yet.'));
        }
        if ((int) $conversation->status !== $status) {
            $conversation->changeStatus($status, $user);
        }

        return Reply::text(__('This ticket is now :status. Its name in Discord can take up to 10 minutes to change.', ['status' => Formatter::statuses()[$status]]));
    }

    protected function assign($conversation, $user, $discord_id)
    {
        $assignee = Account::findActiveUser($discord_id);
        if (!$assignee || !$conversation->mailbox->userHasAccess($assignee->id, $assignee)) {
            return Reply::text(__('That person has not linked a FreeScout account, or can\'t access this mailbox.'));
        }
        if ($conversation->user_id != $assignee->id) {
            $conversation->changeUser($assignee->id, $user);
        }

        return Reply::text(__('This ticket is now assigned to :name.', ['name' => $assignee->getFullName()]));
    }

    protected function unassign($conversation, $user)
    {
        if ($conversation->user_id) {
            $conversation->changeUser(Conversation::USER_UNASSIGNED, $user);
        }

        return Reply::text(__('This ticket is no longer assigned to anyone.'));
    }

    protected function addCustomer($ticket, $conversation, $discord_id, array $person)
    {
        if (!empty($person['bot'])) {
            return Reply::text(__('Bots can\'t be added to a ticket.'));
        }
        if (Participant::forPerson($conversation->id, $discord_id)) {
            return Reply::text(__('That person was already added to this ticket.'));
        }

        try {
            $this->discord->addToThread($ticket->discord_thread_id, $discord_id);
        } catch (DiscordException $e) {
            return Reply::text(__('That person could not be added. Check that they can view this channel. :error', ['error' => $e->getMessage()]));
        }

        // Someone who never confirmed an email address writes as the ticket's customer, because staff vouched for them.
        $account = CustomerAccount::forDiscord($discord_id);
        Participant::create([
            'conversation_id'   => $conversation->id,
            'customer_id'       => $account ? $account->customer_id : $conversation->customer_id,
            'discord_id'        => $discord_id,
            // They got emails so far, so keep sending them.
            'email_replies'     => true,
            'discord_thread_id' => $ticket->discord_thread_id,
        ]);

        return Reply::text(__('Added. They can read this whole thread, and what they write here is added to the ticket as the customer\'s message.'));
    }

    protected function removeCustomer($ticket, $discord_id)
    {
        $participant = Participant::forPerson($ticket->conversation_id, $discord_id);
        if (!$participant) {
            return Reply::text(__('That person is not a customer in this ticket.'));
        }

        try {
            $this->discord->removeFromThread($ticket->discord_thread_id, $discord_id);
        } catch (DiscordException $e) {
            return Reply::text(__('That person could not be removed. :error', ['error' => $e->getMessage()]));
        }
        $participant->delete();

        return Reply::text(__('Removed. They can no longer see this ticket in Discord. The customer gets replies by email.'));
    }
}
