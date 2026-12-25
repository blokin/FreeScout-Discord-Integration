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
use Modules\DiscordIntegration\Entities\Message;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Services\Formatter;
use Modules\DiscordIntegration\Services\Inbox;

class InboxTest extends ModuleTestCase
{
    const TICKET = '100000000000000010';
    const INTENT_ON = 1 << 19;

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
        $this->mailbox = factory(Mailbox::class)->create([
            'ticket_status'   => Mailbox::TICKET_STATUS_PENDING,
            'ticket_assignee' => Mailbox::TICKET_ASSIGNEE_REPLYING_UNASSIGNED,
        ]);
        $this->mailbox->users()->sync([$this->staff->id]);
        $customer = Customer::create('main-address@example.org', ['first_name' => 'Casey']);
        $this->conversation = factory(Conversation::class)->create([
            'mailbox_id'         => $this->mailbox->id,
            'customer_id'        => $customer->id,
            'type'               => Conversation::TYPE_EMAIL,
            'customer_email'     => 'second-address@example.org',
            'created_by_user_id' => $this->staff->id,
            'user_id'            => null,
            'status'             => Conversation::STATUS_ACTIVE,
            'state'              => Conversation::STATE_PUBLISHED,
            'cc'                 => json_encode(['copy@example.org']),
        ]);
        factory(Thread::class)->create([
            'conversation_id' => $this->conversation->id, 'customer_id' => $customer->id, 'type' => Thread::TYPE_CUSTOMER,
            'created_by_customer_id' => $customer->id, 'to' => 'to@example.org', 'body' => 'Help',
        ]);
        Channel::create(['mailbox_id' => $this->mailbox->id, 'guild_id' => self::SERVER, 'channel_id' => self::CHANNEL, 'enabled' => true]);
        Ticket::create([
            'conversation_id' => $this->conversation->id, 'channel_id' => self::CHANNEL,
            'discord_thread_id' => self::TICKET, 'last_message_id' => self::TICKET,
        ]);

        $this->discord->answers = [
            '/applications/@me' => ['flags' => self::INTENT_ON],
            '/guilds/'.self::SERVER.'/threads/active' => function () {
                return ['threads' => [
                    ['id' => '100000000000000099', 'last_message_id' => '900000000000000000'],
                    ['id' => self::TICKET, 'last_message_id' => $this->messages ? end($this->messages)['id'] : null],
                ]];
            },
            '/channels/'.self::TICKET.'/messages' => function ($options) {
                if (!isset($options['query'])) {
                    return ['id' => '1'];
                }
                $new = array_filter($this->messages, function ($message) use ($options) {
                    return (int) $message['id'] > (int) $options['query']['after'];
                });

                // Like Discord: the oldest page, but with its newest message first.
                return array_reverse(array_slice($new, 0, $options['query']['limit']));
            },
        ];
    }

    protected function write($content, array $data = [])
    {
        $message = $data + [
            'id'      => (string) (200000000000000001 + count($this->messages)),
            'type'    => 0,
            'content' => $content,
            'author'  => ['id' => self::PERSON],
        ];
        $this->messages[] = $message;

        return $message;
    }

    protected function sync()
    {
        $this->artisan('discordintegration:sync');
    }

    protected function replies()
    {
        return $this->conversation->threads()->where('type', Thread::TYPE_MESSAGE)->orderBy('id')->get();
    }

    protected function notices()
    {
        return array_values(array_filter(array_map(function ($call) {
            return $call[0] === 'POST' ? $call[2]['json']['content'] ?? '' : '';
        }, $this->discord->calls)));
    }

    protected function reactions()
    {
        return count(array_filter($this->discord->calls, function ($call) {
            return strpos($call[1], '/reactions/') !== false;
        }));
    }

    public function testStaffMessageBecomesAReplyOnce()
    {
        $this->write("It's **fixed**\nBye");
        $this->sync();
        $this->sync();

        $replies = $this->replies();
        $this->assertCount(1, $replies);
        $this->assertStringContainsString('<strong>fixed</strong><br', $replies[0]->body);
        $this->assertSame($this->staff->id, $replies[0]->created_by_user_id);
        $this->assertSame(['second-address@example.org'], $replies[0]->getToArray());
        $this->assertSame(['copy@example.org'], $replies[0]->getCcArray());
        $this->assertSame(1, $this->reactions());

        $conversation = $this->conversation->fresh();
        $this->assertEquals(Conversation::STATUS_PENDING, $conversation->status);
        $this->assertEquals($this->staff->id, $conversation->user_id);
        $this->assertSame(['copy@example.org'], $conversation->getCcArray());
    }

    public function testReplyIsEmailedToTheCustomer()
    {
        Queue::fake();
        $this->write('Hello');
        $this->sync();

        Queue::assertPushed(\App\Jobs\SendReplyToCustomer::class, 1);
    }

    public function testNotifiesOtherStaffLikeAnyOtherReply()
    {
        $other = factory(User::class)->create();
        $this->mailbox->update(['ticket_assignee' => Mailbox::TICKET_ASSIGNEE_KEEP_CURRENT]);
        $this->mailbox->users()->sync([$this->staff->id, $other->id]);
        foreach ([$this->staff, $other] as $user) {
            Subscription::where('user_id', $user->id)->delete();
            Subscription::saveFromArray([Subscription::MEDIUM_EMAIL => [Subscription::EVENT_USER_REPLIED_TO_UNASSIGNED]], $user->id);
        }
        Queue::fake();
        $this->write('Hello');
        $this->sync();

        Queue::assertPushed(\App\Jobs\SendNotificationToUsers::class, function ($job) use ($other) {
            return collect($job->users)->pluck('id')->all() == [$other->id];
        });
        $this->assertSame([], Subscription::$occurred_events);
    }

    public function testDoesNotEchoTheReplyToDiscord()
    {
        $this->write('Hello');
        $this->sync();
        \Eventy::action('conversation.user_replied', $this->conversation->fresh(), $this->replies()[0]);

        $this->assertSame([], $this->discord->posted(self::TICKET));
        $this->assertEquals(Message::SENT, Message::where('thread_id', $this->replies()[0]->id)->first()->status);
    }

    public function testIgnoresBotsAndNotices()
    {
        $this->write('from the bot', ['author' => ['id' => self::BOT, 'bot' => true]]);
        $this->write('from a webhook', ['webhook_id' => '5']);
        $this->write('', ['type' => 1]);
        $this->write('real');
        $this->sync();

        $this->assertCount(1, $this->replies());
        $this->assertSame([], $this->notices());
    }

    public function testKeepsOrderAcrossPages()
    {
        for ($i = 0; $i < 105; $i++) {
            $this->write('', ['type' => 1]);
        }
        $this->write('first');
        $this->write('second', ['type' => 19]);
        $this->sync();

        $this->assertSame(['<p>first</p>', '<p>second</p>'], $this->replies()->pluck('body')->all());
    }

    public function testStrangersAreToldOnce()
    {
        $this->write('hi', ['author' => ['id' => '100000000000000077']]);
        $this->write('hello?', ['author' => ['id' => '100000000000000077']]);
        $this->sync();

        $this->assertCount(0, $this->replies());
        $this->assertCount(1, $this->notices());
        $this->assertStringContainsString('not linked', $this->notices()[0]);
        $this->assertSame(0, $this->reactions());
    }

    public function testStaffNeedAccessAndAnActiveAccount()
    {
        $this->mailbox->users()->sync([]);
        $this->write('no access');
        $this->sync();

        $this->mailbox->users()->sync([$this->staff->id]);
        $this->staff->status = User::STATUS_DISABLED;
        $this->staff->save();
        $this->write('disabled');
        $this->sync();

        $this->assertCount(0, $this->replies());
        $this->assertCount(2, $this->notices());
    }

    public function testOldMessagesAreNotSentAfterAnUpdateOrAPause()
    {
        Ticket::skipUnread(self::CHANNEL);
        $this->write('written before');
        $this->sync();
        $this->write('written after');
        $this->sync();

        $this->assertSame(['<p>written after</p>'], $this->replies()->pluck('body')->all());
    }

    public function testWaitsWhileTheBotCannotReadMessages()
    {
        $this->discord->answers['/applications/@me'] = ['flags' => 0];
        $this->write('');
        $this->sync();

        $this->assertStringContainsString('Message Content Intent', Channel::forMailbox($this->mailbox->id)->last_error);
        $this->assertSame(self::TICKET, Ticket::first()->last_message_id);

        $this->discord->answers['/applications/@me'] = ['flags' => self::INTENT_ON];
        $this->messages[0]['content'] = 'now readable';
        $this->sync();
        $this->assertCount(1, $this->replies());
    }

    public function testAFailedReplyIsTriedAgain()
    {
        $broken = true;
        \Eventy::addAction('thread.created', function () use (&$broken) {
            if ($broken) {
                throw new \Exception('Disk full');
            }
        });
        $this->write('Hello');
        $this->sync();
        $this->assertCount(0, $this->replies());

        $broken = false;
        $this->sync();
        $this->assertCount(1, $this->replies());
    }

    public function testMarkdownIsSafe()
    {
        $html = Formatter::toHtml([
            'content'  => '<script>x</script> <@4> <:wave:123> ![a](https://example.org/a.png) [b](javascript:alert)',
            'mentions' => [['id' => '4', 'username' => 'pat']],
        ]);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('"javascript:', $html);
        $this->assertStringContainsString('@pat :wave:', $html);
    }
}
