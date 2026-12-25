<?php

namespace Modules\DiscordIntegration\Tests;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use App\User;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Formatter;

/**
 * Managing tickets from Discord, the state of their threads, and attachments.
 */
class StaffTest extends ModuleTestCase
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

    public function testStatusButtonsAndCommand()
    {
        $this->command('status', Conversation::STATUS_PENDING);
        $this->assertEquals(Conversation::STATUS_PENDING, $this->conversation->fresh()->status);
        $this->assertSame([['archived' => false, 'name' => $this->threadName('Pending')]], $this->changes());

        $this->send(['type' => 3, 'channel_id' => self::TICKET, 'data' => ['custom_id' => 'ticket.status:3'], 'member' => ['user' => ['id' => self::PERSON]]]);
        $this->assertEquals(Conversation::STATUS_CLOSED, $this->conversation->fresh()->status);
        $this->assertSame([['archived' => false, 'name' => $this->threadName('Closed')], ['archived' => true]], $this->changes());
    }

    public function testOnlyStaffWithAccessCanManageTickets()
    {
        $this->assertStringContainsString('Only support staff', $this->command('status', 3, self::CUSTOMER));
        $this->mailbox->users()->sync([]);
        foreach (['status' => 3, 'assign' => null, 'unassign' => null, 'add-customer' => self::CUSTOMER, 'remove-customer' => self::CUSTOMER] as $name => $value) {
            $this->assertStringContainsString('Only support staff', $this->command($name, $value));
        }

        $this->assertEquals(Conversation::STATUS_ACTIVE, $this->conversation->fresh()->status);
        $this->assertSame(0, Participant::count());
    }

    public function testStatusChangedInFreeScoutReachesDiscord()
    {
        $this->conversation->changeStatus(Conversation::STATUS_CLOSED, $this->staff);
        $this->assertSame([['archived' => false, 'name' => $this->threadName('Closed')], ['archived' => true]], $this->changes());

        $this->conversation->changeStatus(Conversation::STATUS_ACTIVE, $this->staff);
        $this->assertSame([['archived' => false], ['archived' => false, 'name' => $this->threadName('Active')]], $this->changes());
    }

    public function testSpamIsShownAsClosed()
    {
        $this->conversation->changeStatus(Conversation::STATUS_SPAM, $this->staff);
        $this->assertSame($this->threadName('Closed'), $this->changes()[0]['name']);
    }

    public function testArchivesEvenIfRenamingHasToWait()
    {
        $this->discord->answers[self::THREAD] = function ($options) {
            if (isset($options['json']['name'])) {
                $e = new DiscordException('Slow down', 429);
                $e->retry_after = 500;
                throw $e;
            }
        };
        $this->conversation->changeStatus(Conversation::STATUS_CLOSED, $this->staff);

        $ticket = Ticket::first();
        $this->assertTrue($ticket->archived);
        // It is renamed later.
        $this->assertSame($this->threadName('Active'), $ticket->thread_name);
    }

    public function testAMessageJustBeforeClosingIsNotLost()
    {
        $this->messages = [['id' => '200000000000000001', 'type' => 0, 'content' => 'One more thing', 'author' => ['id' => self::PERSON]]];
        $this->conversation->changeStatus(Conversation::STATUS_CLOSED, $this->staff);

        $this->assertSame('<p>One more thing</p>', $this->lastThread()->body);
    }

    public function testACustomerReopensAClosedTicket()
    {
        $this->command('add-customer', self::CUSTOMER);
        $this->command('status', Conversation::STATUS_CLOSED);
        $this->changes();
        $this->write('It broke again', [], self::CUSTOMER);

        $this->assertEquals(Conversation::STATUS_ACTIVE, $this->conversation->fresh()->status);
        $this->assertContains(['archived' => false, 'name' => $this->threadName('Active')], $this->changes());
    }

    public function testAssigns()
    {
        $other = factory(User::class)->create();
        Account::create(['user_id' => $other->id, 'discord_id' => '100000000000000077']);

        $this->command('assign');
        $this->assertEquals($this->staff->id, $this->conversation->fresh()->user_id);

        // The other person can't open this mailbox yet.
        $this->assertStringContainsString('can\'t access', $this->command('assign', '100000000000000077'));
        $this->mailbox->users()->sync([$this->staff->id, $other->id]);
        $this->command('assign', '100000000000000077');
        $this->assertEquals($other->id, $this->conversation->fresh()->user_id);

        $this->command('unassign');
        $this->assertNull($this->conversation->fresh()->user_id);
    }

    public function testAddsAndRemovesACustomer()
    {
        $this->command('add-customer', self::CUSTOMER);
        $this->write('Hi, it is me', [], self::CUSTOMER);
        $this->assertEquals(Thread::TYPE_CUSTOMER, $this->lastThread()->type);
        $this->assertEquals($this->conversation->customer_id, $this->lastThread()->created_by_customer_id);
        // They wrote by email before, so they still get emails.
        $this->assertTrue(Participant::owner($this->conversation)->email_replies);

        $this->command('remove-customer', self::CUSTOMER);
        $this->assertSame(0, Participant::count());
        $this->write('Am I still here?', [], self::CUSTOMER);
        $this->assertSame('<p>Hi, it is me</p>', $this->lastThread()->body);
    }

    public function testASecondCustomerDoesNotTakeOverTheTicket()
    {
        $second = Customer::create('second@example.org', ['first_name' => 'Second']);
        \Modules\DiscordIntegration\Entities\CustomerAccount::create(['discord_id' => self::CUSTOMER, 'customer_id' => $second->id, 'email' => 'second@example.org']);
        $this->command('add-customer', self::CUSTOMER);
        $this->write('Me too', [], self::CUSTOMER);

        $this->assertEquals($second->id, $this->lastThread()->created_by_customer_id);
        $conversation = $this->conversation->fresh();
        $this->assertEquals($this->conversation->customer_id, $conversation->customer_id);
        $this->assertSame('casey@example.org', $conversation->customer_email);
    }

    public function testACustomerWhoCantBeAddedIsNotSaved()
    {
        unset($this->discord->answers[self::THREAD.'/thread-members/'.self::CUSTOMER]);
        $this->assertStringContainsString('could not be added', $this->command('add-customer', self::CUSTOMER));
        $this->assertSame(0, Participant::count());
    }

    public function testFilesFromDiscordAreAttached()
    {
        $this->discord->answers['https://cdn/a.txt'] = 'hello file';
        $this->write('', ['attachments' => [
            ['filename' => 'a.txt', 'size' => 10, 'url' => 'https://cdn/a.txt'],
            ['filename' => 'huge.zip', 'size' => 99 * 1024 * 1024, 'url' => 'https://cdn/huge.zip'],
        ]]);

        $files = $this->lastThread()->attachments;
        $this->assertCount(1, $files);
        $this->assertSame('a.txt', $files[0]->file_name);
        $this->assertSame('hello file', $files[0]->getFileContents());
        $this->assertTrue((bool) $this->lastThread()->has_attachments);
        $this->assertStringContainsString('huge.zip', $this->discord->posted(self::TICKET)[0]['content']);
    }

    public function testATemporaryDownloadErrorLosesNothing()
    {
        $this->discord->answers['https://cdn/a.txt'] = function () {
            throw new DiscordException('Down', 503);
        };
        $this->write('See file', ['attachments' => [['filename' => 'a.txt', 'size' => 10, 'url' => 'https://cdn/a.txt']]]);
        $this->assertSame(0, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());

        $this->discord->answers['https://cdn/a.txt'] = 'x';
        $this->artisan('discordintegration:sync');
        $this->assertSame(1, $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->count());
    }

    public function testFilesFromFreeScoutAreSent()
    {
        $thread = factory(Thread::class)->create([
            'conversation_id' => $this->conversation->id, 'customer_id' => $this->conversation->customer_id, 'to' => 'to@example.org',
            'type' => Thread::TYPE_CUSTOMER, 'body' => 'See picture', 'created_by_customer_id' => $this->conversation->customer_id,
        ]);
        $this->file($thread, 'photo.png', 1000);
        $this->file($thread, 'logo.png', 1000, true);
        $this->file($thread, 'screenshot.png', 50000, true);
        $this->file($thread, 'film.png', 11 * 1024 * 1024);
        \Eventy::action('conversation.customer_replied', $this->conversation, $thread, $this->conversation->customer);

        $calls = array_values(array_filter($this->discord->calls, function ($call) {
            return $call[1] === self::THREAD.'/messages' && isset($call[2]['multipart']);
        }));
        $this->assertCount(1, $calls);
        $files = array_slice($calls[0][2]['multipart'], 1);
        $this->assertSame(['photo.png', 'screenshot.png'], array_column($files, 'filename'));
        $this->assertSame('content of photo.png', $files[0]['contents']);
        $this->assertStringContainsString('film.png', $this->discord->posted(self::TICKET)[0]['embeds'][0]['description']);
    }

    public function testRefusedFilesAreMentioned()
    {
        $this->discord->answers[self::THREAD.'/messages'] = function ($options) {
            if (isset($options['multipart'])) {
                throw new DiscordException('Request entity too large', 413);
            }

            return ['id' => '1'];
        };
        $thread = factory(Thread::class)->create([
            'conversation_id' => $this->conversation->id, 'customer_id' => $this->conversation->customer_id, 'to' => 'to@example.org',
            'type' => Thread::TYPE_CUSTOMER, 'body' => 'See picture', 'created_by_customer_id' => $this->conversation->customer_id,
        ]);
        $this->file($thread, 'photo.png', 1000);
        \Eventy::action('conversation.customer_replied', $this->conversation, $thread, $this->conversation->customer);

        $posted = $this->discord->posted(self::TICKET);
        $this->assertSame(Formatter::missingFiles(['photo.png']), end($posted)['content']);
    }
}
