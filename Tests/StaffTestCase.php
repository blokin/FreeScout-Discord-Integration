<?php

namespace Modules\DiscordIntegration\Tests;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\User;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Ticket;

/**
 * A ticket with a Discord thread, and a staff member who linked their account.
 */
abstract class StaffTestCase extends ModuleTestCase
{
    const TICKET = '100000000000000010';
    const THREAD = '/channels/'.self::TICKET;
    const CUSTOMER = '100000000000000066';

    protected $staff;
    protected $mailbox;
    protected $conversation;
    protected $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Cache::flush();

        $this->staff = factory(User::class)->create();
        Account::create(['user_id' => $this->staff->id, 'discord_id' => self::PERSON]);
        $this->mailbox = factory(Mailbox::class)->create(['ticket_status' => Mailbox::TICKET_STATUS_KEEP_CURRENT]);
        $this->mailbox->users()->sync([$this->staff->id]);
        Channel::create(['mailbox_id' => $this->mailbox->id, 'guild_id' => self::SERVER, 'channel_id' => self::CHANNEL, 'enabled' => true]);

        $customer = Customer::create('casey@example.org', ['first_name' => 'Casey']);
        $this->conversation = factory(Conversation::class)->create([
            'mailbox_id' => $this->mailbox->id, 'customer_id' => $customer->id, 'customer_email' => 'casey@example.org',
            'created_by_user_id' => $this->staff->id, 'user_id' => null, 'type' => Conversation::TYPE_EMAIL,
            'status' => Conversation::STATUS_ACTIVE, 'state' => Conversation::STATE_PUBLISHED, 'subject' => 'Printer',
        ]);
        Ticket::create([
            'conversation_id' => $this->conversation->id, 'channel_id' => self::CHANNEL, 'discord_thread_id' => self::TICKET,
            'last_message_id' => self::TICKET, 'thread_name' => $this->threadName('Active'),
        ]);

        $this->discord->answers = [
            self::THREAD => ['id' => self::TICKET],
            self::THREAD.'/thread-members/'.self::CUSTOMER => null,
            self::THREAD.'/messages' => function ($options) {
                if (!isset($options['query'])) {
                    return ['id' => '1'];
                }

                return array_values(array_filter($this->messages, function ($message) use ($options) {
                    return (int) $message['id'] > (int) $options['query']['after'];
                }));
            },
            '/guilds/'.self::SERVER.'/threads/active' => function () {
                return ['threads' => [['id' => self::TICKET, 'last_message_id' => $this->messages ? $this->messages[0]['id'] : self::TICKET]]];
            },
        ];
    }

    protected function threadName($status)
    {
        return '['.$status.'] #'.$this->conversation->number.' Printer';
    }

    protected function command($name, $value = null, $person = self::PERSON)
    {
        return $this->send([
            'type' => 2, 'channel_id' => self::TICKET, 'member' => ['user' => ['id' => $person]],
            'data' => ['name' => $name, 'options' => $value === null ? [] : [['name' => 'x', 'value' => $value]]],
        ])->assertStatus(200)->json()['data']['content'];
    }

    /**
     * Changes made to the Discord thread.
     */
    protected function changes()
    {
        $changes = [];
        foreach ($this->discord->calls as $call) {
            if ($call[0] === 'PATCH') {
                $changes[] = $call[2]['json'];
            }
        }
        $this->discord->calls = [];

        return $changes;
    }

    protected function write($content, array $data = [], $person = self::PERSON)
    {
        $this->messages = [$data + ['id' => (string) (200000000000000001 + count($this->messages) + mt_rand(1, 1000000)), 'type' => 0, 'content' => $content, 'author' => ['id' => $person]]];
        $this->artisan('discordintegration:sync');
    }

    protected function lastThread()
    {
        return $this->conversation->threads()->orderBy('id', 'desc')->first();
    }

    protected function file($thread, $name, $size, $embedded = false)
    {
        $file = Attachment::create($name, 'image/png', null, 'content of '.$name, '', $embedded, $thread->id);
        Attachment::where('id', $file->id)->update(['size' => $size]);
    }
}
