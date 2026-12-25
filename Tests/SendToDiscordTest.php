<?php

namespace Modules\DiscordIntegration\Tests;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;
use App\User;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Message;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Formatter;
use Modules\DiscordIntegration\Services\Outbox;

class SendToDiscordTest extends ModuleTestCase
{
    const TICKET = '100000000000000010';

    protected $staff;
    protected $mailbox;
    protected $customer;
    protected $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = factory(User::class)->create(['first_name' => 'Pat', 'last_name' => 'Staff']);
        $this->mailbox = factory(Mailbox::class)->create(['name' => 'Help Team', 'from_name' => Mailbox::FROM_NAME_MAILBOX]);
        $this->mailbox->users()->sync([$this->staff->id]);
        $this->customer = factory(Customer::class)->create(['first_name' => 'Casey', 'last_name' => 'Buyer']);
        $this->conversation = factory(Conversation::class)->create([
            'mailbox_id'         => $this->mailbox->id,
            'customer_id'        => $this->customer->id,
            'created_by_user_id' => $this->staff->id,
            'status'             => Conversation::STATUS_ACTIVE,
            'subject'            => 'My printer is on fire',
        ]);
        Channel::create(['mailbox_id' => $this->mailbox->id, 'guild_id' => self::SERVER, 'channel_id' => self::CHANNEL, 'enabled' => true]);

        $this->discord->answers = [
            '/channels/'.self::CHANNEL.'/threads' => ['id' => self::TICKET],
            '/channels/'.self::TICKET.'/messages' => ['id' => '1'],
        ];
    }

    protected function message($body, $type = Thread::TYPE_CUSTOMER, array $data = [])
    {
        return factory(Thread::class)->create($data + [
            'conversation_id'        => $this->conversation->id,
            'customer_id'            => $this->customer->id,
            'to'                     => 'to@example.org',
            'type'                   => $type,
            'body'                   => $body,
            'created_by_customer_id' => $type === Thread::TYPE_CUSTOMER ? $this->customer->id : null,
            'created_by_user_id'     => $type === Thread::TYPE_CUSTOMER ? null : $this->staff->id,
        ]);
    }

    protected function customerWrites($body, $action = 'conversation.customer_replied')
    {
        $thread = $this->message($body);
        \Eventy::action($action, $this->conversation, $thread, $this->customer);

        return $thread;
    }

    protected function descriptions()
    {
        return array_map(function ($body) {
            return $body['embeds'][0]['description'];
        }, $this->discord->posted(self::TICKET));
    }

    protected function threadsCreated()
    {
        return array_values(array_filter($this->discord->calls, function ($call) {
            return $call[1] === '/channels/'.self::CHANNEL.'/threads';
        }));
    }

    public function testANewTicketGetsOnePrivateThread()
    {
        $this->customerWrites('<p>Help!</p>', 'conversation.created_by_customer');
        $this->customerWrites('<p>Hello?</p>');

        $created = $this->threadsCreated();
        $this->assertCount(1, $created);
        $this->assertSame(12, $created[0][2]['json']['type']);
        $this->assertFalse($created[0][2]['json']['invitable']);
        $this->assertSame('[Active] #'.$this->conversation->number.' My printer is on fire', $created[0][2]['json']['name']);

        $this->assertSame(['Help!', 'Hello?'], $this->descriptions());
        $this->assertSame('Casey Buyer', $this->discord->posted(self::TICKET)[0]['embeds'][0]['author']['name']);
        $this->assertSame(['parse' => []], $this->discord->posted(self::TICKET)[0]['allowed_mentions']);
    }

    public function testRealStaffReplyArrivesAndRealNoteDoesNot()
    {
        $this->conversation->createUserThread($this->staff, '<p>secret note</p>', ['type' => Thread::TYPE_NOTE]);
        $this->assertSame([], $this->discord->calls);

        $this->conversation->createUserThread($this->staff, '<p>public reply</p>');
        $this->assertSame(['public reply'], $this->descriptions());
        // The mailbox is set to show its own name to customers, not the staff member's.
        $this->assertSame('Help Team', $this->discord->posted(self::TICKET)[0]['embeds'][0]['author']['name']);
        $this->assertStringNotContainsString('secret', json_encode($this->discord->calls));
    }

    public function testNotesAreRefusedEvenIfQueued()
    {
        $note = $this->message('secret', Thread::TYPE_NOTE);
        Outbox::add($this->conversation, $note);
        $this->assertSame([], $this->discord->calls);

        Message::create(['conversation_id' => $this->conversation->id, 'thread_id' => $note->id]);
        $this->customerWrites('hello');
        $this->assertSame(['hello'], $this->descriptions());
    }

    public function testDraftsAndHiddenMessagesAreNotSent()
    {
        foreach ([Thread::STATE_DRAFT, Thread::STATE_HIDDEN, Thread::STATE_REVIEW] as $state) {
            Outbox::add($this->conversation, $this->message('no', Thread::TYPE_MESSAGE, ['state' => $state]));
        }
        $this->assertSame([], $this->discord->calls);
    }

    public function testSpamAndDisabledMailboxesAreNotSent()
    {
        $this->conversation->status = Conversation::STATUS_SPAM;
        $this->conversation->save();
        $this->customerWrites('buy now');

        $this->conversation->status = Conversation::STATUS_ACTIVE;
        $this->conversation->save();
        Channel::forMailbox($this->mailbox->id)->update(['enabled' => false]);
        $this->customerWrites('hello');

        $this->assertSame([], $this->discord->calls);
    }

    public function testAddsOnlyLinkedStaffWithAccess()
    {
        $outsider = factory(User::class)->create();
        Account::create(['user_id' => $this->staff->id, 'discord_id' => self::PERSON]);
        Account::create(['user_id' => $outsider->id, 'discord_id' => '100000000000000098']);

        // Adding people fails here, which must not stop the message.
        $this->customerWrites('hello');

        $paths = array_column($this->discord->calls, 1);
        $this->assertContains('/channels/'.self::TICKET.'/thread-members/'.self::PERSON, $paths);
        $this->assertNotContains('/channels/'.self::TICKET.'/thread-members/100000000000000098', $paths);
        $this->assertSame(['hello'], $this->descriptions());
    }

    public function testPingsTheAssigneeExceptForTheirOwnReplies()
    {
        $other = factory(User::class)->create();
        $this->mailbox->users()->sync([$this->staff->id, $other->id]);
        Account::create(['user_id' => $this->staff->id, 'discord_id' => self::PERSON]);

        $this->customerWrites('unassigned @everyone');
        $this->conversation->user_id = $this->staff->id;
        $this->conversation->save();
        $this->customerWrites(str_repeat('long ', 1000));
        $this->conversation->createUserThread($this->staff, 'my own reply');
        $this->conversation->createUserThread($other, 'a colleague replies');

        $posted = $this->discord->posted(self::TICKET);
        $pings = array_map(function ($body) {
            return $body['content'] ?? '';
        }, $posted);
        // The long message has two parts and pings only once.
        $ping = '<@'.self::PERSON.'>';
        $this->assertSame(['', $ping, '', '', $ping], $pings);
        $this->assertSame(['parse' => [], 'users' => [self::PERSON]], $posted[1]['allowed_mentions']);
        $this->assertSame(['parse' => []], $posted[0]['allowed_mentions']);
    }

    public function testPingsTheRoleWhileUnassigned()
    {
        $role = '100000000000000020';
        Channel::forMailbox($this->mailbox->id)->update(['ping_role_id' => $role]);

        $this->customerWrites('help');
        $this->conversation->createUserThread($this->staff, 'a staff reply');
        $this->conversation->user_id = $this->staff->id;
        $this->conversation->save();
        $this->customerWrites('assigned to someone without a linked account');

        $posted = $this->discord->posted(self::TICKET);
        $this->assertCount(3, $posted);
        $this->assertSame('<@&'.$role.'>', $posted[0]['content']);
        $this->assertSame(['parse' => [], 'roles' => [$role]], $posted[0]['allowed_mentions']);
        $this->assertArrayNotHasKey('content', $posted[1]);
        $this->assertArrayNotHasKey('content', $posted[2]);
    }

    public function testDoesNotPingAnAssigneeWithoutAccess()
    {
        $outsider = factory(User::class)->create();
        Account::create(['user_id' => $outsider->id, 'discord_id' => self::PERSON]);
        $this->conversation->user_id = $outsider->id;
        $this->conversation->save();

        $this->customerWrites('hello');

        $this->assertArrayNotHasKey('content', $this->discord->posted(self::TICKET)[0]);
    }

    public function testRecreatesADeletedThread()
    {
        $this->customerWrites('one');
        unset($this->discord->answers['/channels/'.self::TICKET.'/messages']);
        $this->discord->answers['/channels/'.self::CHANNEL.'/threads'] = ['id' => '100000000000000011'];
        $this->discord->answers['/channels/100000000000000011/messages'] = ['id' => '2'];

        $this->customerWrites('two');

        $this->assertCount(1, $this->discord->posted('100000000000000011'));
        $this->assertSame('100000000000000011', Ticket::where('conversation_id', $this->conversation->id)->value('discord_thread_id'));
    }

    public function testAMovedTicketUsesTheNewMailboxesChannel()
    {
        $this->customerWrites('one');
        $other = factory(Mailbox::class)->create();
        Channel::create(['mailbox_id' => $other->id, 'guild_id' => self::SERVER, 'channel_id' => '100000000000000020', 'enabled' => true]);
        $this->discord->answers['/channels/100000000000000020/threads'] = ['id' => '100000000000000021'];
        $this->discord->answers['/channels/100000000000000021/messages'] = ['id' => '3'];
        $this->conversation->mailbox_id = $other->id;
        $this->conversation->save();

        $this->customerWrites('two');

        $this->assertSame(['one'], $this->descriptions());
        $this->assertCount(1, $this->discord->posted('100000000000000021'));
    }

    public function testFailedMessagesWaitAndAreSentInOrderAfterSaving()
    {
        $this->discord->answers['/channels/'.self::CHANNEL.'/threads'] = function () {
            throw new DiscordException('Missing Permissions (403)', 403);
        };
        $this->customerWrites('one');
        $this->customerWrites('two');
        $this->assertStringContainsString('Missing Permissions', Channel::forMailbox($this->mailbox->id)->last_error);

        $this->discord->answers['/channels/'.self::CHANNEL.'/threads'] = ['id' => self::TICKET];
        Outbox::retry($this->mailbox->id);

        $this->assertSame(['one', 'two'], $this->descriptions());
        $this->assertNull(Channel::forMailbox($this->mailbox->id)->last_error);
    }

    public function testOneRefusedMessageDoesNotBlockTheNext()
    {
        $this->discord->answers['/channels/'.self::TICKET.'/messages'] = function ($options) {
            if ($options['json']['embeds'][0]['description'] === 'bad') {
                throw new DiscordException('Invalid Form Body (400)', 400);
            }

            return ['id' => '1'];
        };
        $bad = $this->customerWrites('bad');
        $this->customerWrites('good');

        $this->assertSame(Message::SKIPPED, (int) Message::where('thread_id', $bad->id)->value('status'));
        $this->assertSame(['bad', 'good'], $this->descriptions());
    }

    public function testLongMessagesAreSplitAndResumeWhereTheyStopped()
    {
        $text = trim(str_repeat('word ', 2000));
        $fail = true;
        $this->discord->answers['/channels/'.self::TICKET.'/messages'] = function ($options) use (&$fail) {
            if ($fail && substr($options['json']['nonce'], -2) === '-1') {
                throw new DiscordException('Server error (500)', 500);
            }

            return ['id' => '1'];
        };
        $this->customerWrites($text);
        $fail = false;
        $this->discord->calls = [];
        Outbox::retry($this->mailbox->id);

        // Part 0 went out before the failure, so only 1 and 2 remain.
        $this->assertCount(2, $this->descriptions());
        foreach ($this->discord->posted(self::TICKET) as $body) {
            $this->assertLessThanOrEqual(25, strlen($body['nonce']));
        }

        $parts = Formatter::parts($this->message($text), $this->conversation);
        $joined = implode(' ', array_map(function ($part) {
            return $part['embeds'][0]['description'];
        }, $parts));
        $this->assertSame($text, $joined);
        $this->assertCount(5, Formatter::parts($this->message(str_repeat('é', 50000)), $this->conversation));
    }

    public function testFormatting()
    {
        $body = '<h1>Title</h1><p>Some <b>bold</b> text</p><p><a href="https://evil.example">https://good.example</a></p>';
        $text = Formatter::parts($this->message($body), $this->conversation)[0]['embeds'][0]['description'];

        $this->assertStringContainsString('Title', $text);
        $this->assertStringContainsString('Some bold text', $text);
        $this->assertStringContainsString('https://evil.example', $text);
        $this->assertSame('(no text)', Formatter::parts($this->message('<p> </p>'), $this->conversation)[0]['embeds'][0]['description']);

        $this->conversation->subject = str_repeat('long ', 50);
        $this->assertSame(100, mb_strlen(Formatter::threadName($this->conversation)));
    }
}
