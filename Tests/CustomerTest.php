<?php

namespace Modules\DiscordIntegration\Tests;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Subscription;
use App\Thread;
use App\User;
use Illuminate\Support\Facades\Queue;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\CustomerAccount;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Entities\TicketRequest;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Jobs\SendConfirmation;
use Modules\DiscordIntegration\Mail\ConfirmEmail;

class CustomerTest extends ModuleTestCase
{
    const TICKET = '100000000000000010';
    const ROLE = '100000000000000020';
    const EMAIL = 'casey@example.org';

    protected $mailbox;
    protected $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Cache::flush();

        $this->mailbox = factory(Mailbox::class)->create(['name' => 'Help Team', 'auto_reply_enabled' => true]);
        Channel::create([
            'mailbox_id' => $this->mailbox->id, 'guild_id' => self::SERVER, 'channel_id' => self::CHANNEL,
            'enabled' => true, 'ping_role_id' => self::ROLE,
        ]);
        $this->discord->answers = [
            '/channels/'.self::CHANNEL.'/threads' => ['id' => self::TICKET],
            '/channels/'.self::TICKET.'/thread-members/'.self::PERSON => null,
            '/channels/'.self::TICKET.'/messages' => function ($options) {
                return isset($options['query']) ? $this->messages : ['id' => '1'];
            },
            '/guilds/'.self::SERVER.'/threads/active' => function () {
                return ['threads' => [['id' => self::TICKET, 'last_message_id' => $this->messages[0]['id'] ?? self::TICKET]]];
            },
        ];
    }

    protected function press($id, $person = self::PERSON, array $more = [])
    {
        return $this->send($more + ['type' => 3, 'data' => ['custom_id' => $id], 'member' => ['user' => ['id' => $person, 'username' => 'casey.b']]])
            ->assertStatus(200)->json();
    }

    protected function submit(array $values, $person = self::PERSON)
    {
        $fields = [];
        foreach ($values + ['subject' => 'My printer', 'body' => 'It **burns**', 'email_replies' => '0'] as $id => $value) {
            $fields[] = ['type' => 18, 'component' => ['custom_id' => $id] + ($id === 'email_replies' ? ['values' => [$value]] : ['value' => $value])];
        }

        return $this->press('ticket.open:'.$this->mailbox->id, $person, [
            'type' => 5, 'data' => ['custom_id' => 'ticket.open:'.$this->mailbox->id, 'components' => $fields],
        ])['data'];
    }

    protected function fieldNames(array $form)
    {
        return array_map(function ($field) {
            return $field['component']['custom_id'];
        }, $form['data']['components']);
    }

    /**
     * Open a ticket as a customer who already confirmed their address.
     */
    protected function openTicket(array $values = [])
    {
        $customer = Customer::getByEmail(self::EMAIL) ?: Customer::create(self::EMAIL, ['first_name' => 'Casey']);
        CustomerAccount::firstOrCreate(['discord_id' => self::PERSON], ['customer_id' => $customer->id, 'email' => self::EMAIL]);
        $this->submit($values);

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    public function testNewCustomerConfirmsTheirEmailFirst()
    {
        Queue::fake();
        $form = $this->press('ticket.open:'.$this->mailbox->id);
        $this->assertSame(9, $form['type']);
        $this->assertSame(['email', 'subject', 'body', 'email_replies'], $this->fieldNames($form));

        $this->submit(['email' => 'Casey@Example.org']);
        $this->assertSame(0, Conversation::where('mailbox_id', $this->mailbox->id)->count());
        $this->assertNull(Customer::getByEmail(self::EMAIL));
        Queue::assertPushed(SendConfirmation::class, 1);
        $this->assertSame(self::EMAIL, TicketRequest::first()->email);

        $url = TicketRequest::first()->url();
        // Opening the link is not enough, because email scanners do that too.
        $this->assertPageShows('casey.b', $this->get($url));
        $this->assertSame(0, Conversation::where('mailbox_id', $this->mailbox->id)->count());

        $this->assertPageShows('Your ticket is open', $this->post($url));
        $this->assertPageShows('no longer works', $this->post($url));

        $tickets = Conversation::where('mailbox_id', $this->mailbox->id)->get();
        $this->assertCount(1, $tickets);
        $this->assertSame('My printer', $tickets[0]->subject);
        $this->assertSame(self::EMAIL, $tickets[0]->customer_email);
        $this->assertStringContainsString('<strong>burns</strong>', $tickets[0]->threads()->first()->body);
        $this->assertEquals($tickets[0]->customer_id, CustomerAccount::forDiscord(self::PERSON)->customer_id);

        // They are not asked again.
        $this->assertSame(['subject', 'body', 'email_replies'], $this->fieldNames($this->press('ticket.open:'.$this->mailbox->id)));
    }

    public function testTheTicketAppearsInDiscordForTheCustomer()
    {
        $ticket = $this->openTicket();

        $posted = $this->discord->posted(self::TICKET);
        $this->assertCount(1, $posted);
        $this->assertSame('It burns', $posted[0]['embeds'][0]['description']);
        $this->assertSame('<@&'.self::ROLE.'>', $posted[0]['content']);
        $this->assertSame('ticket.email', $posted[0]['components'][1]['components'][0]['custom_id']);
        $this->assertSame(self::TICKET, Participant::owner($ticket)->discord_thread_id);
        $this->assertContains('/channels/'.self::TICKET.'/thread-members/'.self::PERSON, array_column($this->discord->calls, 1));
    }

    public function testConfirmingLinksAnExistingCustomer()
    {
        Queue::fake();
        $customer = Customer::create(self::EMAIL, ['first_name' => 'Known']);
        $this->submit(['email' => self::EMAIL]);
        $this->post(TicketRequest::first()->url());

        $this->assertEquals($customer->id, CustomerAccount::forDiscord(self::PERSON)->customer_id);
        $this->assertSame('Known', $customer->fresh()->first_name);
    }

    public function testWrongAndExpiredLinks()
    {
        Queue::fake();
        $this->submit(['email' => self::EMAIL]);
        $request = TicketRequest::first();
        $this->assertPageShows('no longer works', $this->post(route('discordintegration.confirm', ['id' => $request->id, 'key' => str_repeat('0', 64)])));

        $request->update(['expires_at' => now()->subMinute()]);
        $this->assertPageShows('no longer works', $this->post($request->url()));
        $this->assertSame(0, Conversation::where('mailbox_id', $this->mailbox->id)->count());

        $this->artisan('discordintegration:sync');
        $this->assertSame(0, TicketRequest::count());
    }

    public function testLimitsEmails()
    {
        Queue::fake();
        $id = 'ticket.resend:';
        $this->submit(['email' => self::EMAIL]);
        $id .= TicketRequest::first()->id;
        // Other people can't resend it, and nobody can do it repeatedly.
        $this->press($id, '100000000000000077');
        Queue::assertPushed(SendConfirmation::class, 1);
        $this->press($id);
        $this->press($id);
        Queue::assertPushed(SendConfirmation::class, 2);

        // The limit counts per address, whoever asks.
        for ($i = 0; $i < 5; $i++) {
            $reply = $this->submit(['email' => self::EMAIL], '10000000000000008'.$i);
        }
        $this->assertStringContainsString('too many', $reply['content']);
        $this->assertSame(3, TicketRequest::count());
    }

    public function testRejectsBadAddresses()
    {
        Queue::fake();
        foreach (['nonsense', 'a@b', $this->mailbox->email] as $email) {
            $this->assertStringContainsString('does not look right', $this->submit(['email' => $email])['content']);
        }
        Queue::assertNotPushed(SendConfirmation::class);
    }

    public function testClosedChannelTakesNoTickets()
    {
        Channel::forMailbox($this->mailbox->id)->update(['enabled' => false]);
        $this->assertSame(4, $this->press('ticket.open:'.$this->mailbox->id)['type']);
    }

    public function testRepliesAreOnlyEmailedIfTheCustomerWantsThem()
    {
        $staff = factory(User::class)->create();
        $this->mailbox->users()->sync([$staff->id]);
        Queue::fake();
        $ticket = $this->openTicket();
        Queue::assertNotPushed(\App\Jobs\SendAutoReply::class);

        $ticket->createUserThread($staff, 'Discord only');
        Queue::assertNotPushed(\App\Jobs\SendReplyToCustomer::class);

        // The button works for the customer only.
        Ticket::create(['conversation_id' => $ticket->id, 'channel_id' => self::CHANNEL, 'discord_thread_id' => self::TICKET]);
        $this->press('ticket.email', '100000000000000077', ['channel_id' => self::TICKET]);
        $this->assertFalse(Participant::owner($ticket)->email_replies);
        $this->press('ticket.email', self::PERSON, ['channel_id' => self::TICKET]);
        $this->assertTrue(Participant::owner($ticket)->email_replies);

        $ticket->createUserThread($staff, 'Both');
        Queue::assertPushed(\App\Jobs\SendReplyToCustomer::class, 1);
    }

    public function testStaffRepliesPingTheCustomer()
    {
        $staff = factory(User::class)->create();
        $this->openTicket()->createUserThread($staff, 'Try water');

        $this->assertSame('<@'.self::PERSON.'>', $this->discord->posted(self::TICKET)[1]['content']);
    }

    public function testCustomerAnswersFromDiscord()
    {
        $ticket = $this->openTicket();
        // Staff who open a ticket are the customer there.
        $staff = factory(User::class)->create();
        $this->mailbox->users()->sync([$staff->id]);
        Account::create(['user_id' => $staff->id, 'discord_id' => self::PERSON]);
        $ticket->status = Conversation::STATUS_CLOSED;
        $ticket->save();

        $this->messages = [['id' => '200000000000000001', 'type' => 0, 'content' => 'Still burning', 'author' => ['id' => self::PERSON]]];
        $this->artisan('discordintegration:sync');

        $reply = $ticket->threads()->orderBy('id', 'desc')->first();
        $this->assertSame('<p>Still burning</p>', $reply->body);
        $this->assertEquals(Thread::TYPE_CUSTOMER, $reply->type);
        $this->assertEquals(Conversation::STATUS_ACTIVE, $ticket->fresh()->status);

        // The message is already in Discord, so only a ping for staff is posted.
        $posted = $this->discord->posted(self::TICKET);
        $this->assertCount(2, $posted);
        $this->assertSame('<@&'.self::ROLE.'>', $posted[1]['content']);
        $this->assertArrayNotHasKey('embeds', $posted[1]);
    }

    public function testStaffAreEmailedAboutCustomerMessages()
    {
        $staff = factory(User::class)->create();
        $this->mailbox->users()->sync([$staff->id]);
        Subscription::where('user_id', $staff->id)->delete();
        Subscription::saveFromArray([Subscription::MEDIUM_EMAIL => [Subscription::EVENT_CUSTOMER_REPLIED_TO_UNASSIGNED, Subscription::EVENT_NEW_CONVERSATION]], $staff->id);
        Subscription::$occurred_events = [];
        Queue::fake();
        $ticket = $this->openTicket();
        Queue::assertPushed(\App\Jobs\SendNotificationToUsers::class, 1);

        Ticket::create(['conversation_id' => $ticket->id, 'channel_id' => self::CHANNEL, 'discord_thread_id' => self::TICKET, 'last_message_id' => self::TICKET]);
        $this->messages = [['id' => '200000000000000001', 'type' => 0, 'content' => 'Hello?', 'author' => ['id' => self::PERSON]]];
        $this->artisan('discordintegration:sync');
        Queue::assertPushed(\App\Jobs\SendNotificationToUsers::class, 2);
    }

    public function testEmailsCustomersWhoCantSeeTheThread()
    {
        $this->discord->answers['/channels/'.self::TICKET.'/thread-members/'.self::PERSON] = function () {
            throw new DiscordException('Missing Access (403)', 403);
        };
        $ticket = $this->openTicket();

        $this->assertTrue(Participant::owner($ticket)->email_replies);
        $this->assertStringContainsString('could not be added', Channel::forMailbox($this->mailbox->id)->last_error);
    }

    public function testMergedCustomersKeepTheirTickets()
    {
        $ticket = $this->openTicket();
        $other = Customer::create('other@example.org', ['first_name' => 'Other']);
        \Eventy::action('customer.merged', $other, $ticket->customer, null);

        $this->assertEquals($other->id, CustomerAccount::forDiscord(self::PERSON)->customer_id);
        $this->assertEquals($other->id, Participant::where('conversation_id', $ticket->id)->first()->customer_id);
    }

    public function testPostsTheButton()
    {
        $this->loginAs(User::ROLE_ADMIN);
        $this->discord->answers['/channels/'.self::CHANNEL.'/messages'] = ['id' => '1'];
        $this->discord->answers['/applications/@me'] = ['interactions_endpoint_url' => null];
        $url = route('discordintegration.mailbox.button', ['id' => $this->mailbox->id]);

        $this->post($url)->assertSessionHas('flash_error');
        $this->assertCount(0, $this->discord->posted(self::CHANNEL));

        $this->discord->answers['/applications/@me'] = ['interactions_endpoint_url' => 'https://example.org/'];
        $this->post($url)->assertSessionHas('flash_success');
        $this->assertSame('ticket.open:'.$this->mailbox->id, $this->discord->posted(self::CHANNEL)[0]['components'][0]['components'][0]['custom_id']);
    }

    public function testConfirmationEmailLeavesOutWhatTheSenderWrote()
    {
        Queue::fake();
        $this->submit(['email' => self::EMAIL, 'subject' => 'Cheap pills']);
        $html = (new ConfirmEmail(TicketRequest::first()))->render();

        $this->assertStringContainsString(TicketRequest::first()->url(), $html);
        $this->assertStringNotContainsString('Cheap pills', $html);
    }
}
