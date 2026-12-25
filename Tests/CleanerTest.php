<?php

namespace Modules\DiscordIntegration\Tests;

use App\Conversation;
use App\Thread;
use Carbon\Carbon;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Message;
use Modules\DiscordIntegration\Entities\Participant;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;

class CleanerTest extends StaffTestCase
{
    const NEW_THREAD = '300000000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        Channel::query()->update(['delete_after_days' => 7]);
        $this->conversation->changeStatus(Conversation::STATUS_CLOSED, $this->staff);
        $this->closedFor(8);
    }

    protected function closedFor($days, array $changes = [])
    {
        $date = Carbon::now()->subDays($days);
        Conversation::where('id', $this->conversation->id)->update($changes + ['created_at' => $date, 'closed_at' => $date, 'last_reply_at' => $date, 'user_updated_at' => $date]);
    }

    /**
     * Run the scheduled command and return the threads it deleted.
     */
    protected function clean()
    {
        $this->discord->calls = [];
        $this->artisan('discordintegration:sync');

        return array_values(array_map(function ($call) {
            return $call[1];
        }, array_filter($this->discord->calls, function ($call) {
            return $call[0] === 'DELETE';
        })));
    }

    public function testDeletesTheThreadButNotTheTicket()
    {
        $this->assertSame([self::THREAD], $this->clean());
        $this->assertSame(0, Ticket::count());
        $this->assertNotNull($this->conversation->fresh());
        $this->assertSame([], $this->clean());
    }

    public function testKeepsThreadsThatAreNotDue()
    {
        $this->closedFor(6);
        $this->assertSame([], $this->clean());

        // A reply, or closing it again, starts the wait again.
        foreach (['last_reply_at', 'closed_at', 'user_updated_at'] as $date) {
            $this->closedFor(8, [$date => Carbon::now()->subDays(6)]);
            $this->assertSame([], $this->clean(), $date);
        }

        // A new ticket is safe even if FreeScout never filled in the other dates.
        $this->closedFor(8, ['created_at' => Carbon::now(), 'closed_at' => null, 'last_reply_at' => null, 'user_updated_at' => null]);
        $this->assertSame([], $this->clean());

        foreach ([Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING] as $status) {
            $this->closedFor(8, ['status' => $status]);
            $this->assertSame([], $this->clean());
        }
    }

    public function testKeepsEverythingUnlessTurnedOn()
    {
        Channel::query()->update(['delete_after_days' => null]);
        $this->assertSame([], $this->clean());

        Channel::query()->update(['delete_after_days' => 7, 'enabled' => false]);
        $this->assertSame([], $this->clean());
    }

    public function testKeepsAThreadWithUnsentMessages()
    {
        Message::create(['conversation_id' => $this->conversation->id, 'thread_id' => 1]);
        $this->assertSame([], $this->clean());
    }

    public function testALastMinuteReplySavesTheThread()
    {
        // The list of open threads doesn't show it yet.
        $this->discord->answers['/guilds/'.self::SERVER.'/threads/active'] = ['threads' => []];
        $this->messages = [['id' => '200000000000000001', 'type' => 0, 'content' => 'Wait', 'author' => ['id' => self::PERSON]]];

        $this->assertSame([], $this->clean());
        $this->assertSame('<p>Wait</p>', $this->lastThread()->body);
        $this->assertSame(1, Ticket::count());
    }

    public function testNoticesFromTheBotDoNotDelayIt()
    {
        $this->messages = [['id' => '200000000000000001', 'type' => 4, 'content' => 'new name', 'author' => ['id' => self::BOT, 'bot' => true]]];
        $this->assertSame([self::THREAD], $this->clean());
    }

    public function testForgetsAThreadThatIsAlreadyGone()
    {
        unset($this->discord->answers[self::THREAD], $this->discord->answers[self::THREAD.'/messages']);
        $this->clean();
        $this->assertSame(0, Ticket::count());
    }

    public function testTriesAgainAfterAnError()
    {
        $this->discord->answers[self::THREAD] = function () {
            throw new DiscordException('Missing Permissions (403)', 403);
        };
        $this->clean();
        $this->assertSame(1, Ticket::count());
        $this->assertStringContainsString('Missing Permissions', Channel::first()->last_error);

        $this->discord->answers[self::THREAD] = null;
        $this->assertSame([self::THREAD], $this->clean());
        $this->assertSame(0, Ticket::count());
    }

    public function testAReplyByEmailLaterStartsANewThread()
    {
        Participant::create([
            'conversation_id' => $this->conversation->id, 'customer_id' => $this->conversation->customer_id,
            'discord_id' => self::CUSTOMER, 'discord_thread_id' => self::TICKET,
        ]);
        Message::create(['conversation_id' => $this->conversation->id, 'thread_id' => 1, 'status' => Message::SENT, 'parts_sent' => 1]);
        $this->clean();

        $this->discord->answers['/channels/'.self::CHANNEL.'/threads'] = ['id' => self::NEW_THREAD];
        $this->discord->answers['/channels/'.self::NEW_THREAD] = null;
        $this->discord->answers['/channels/'.self::NEW_THREAD.'/messages'] = ['id' => '1'];
        $this->discord->answers['/channels/'.self::NEW_THREAD.'/thread-members/'.self::PERSON] = null;
        $this->discord->answers['/channels/'.self::NEW_THREAD.'/thread-members/'.self::CUSTOMER] = null;

        $conversation = $this->conversation->fresh();
        Thread::createExtended(['type' => Thread::TYPE_CUSTOMER, 'body' => 'It is back'], $conversation, $conversation->customer);

        $this->assertSame(self::NEW_THREAD, Ticket::first()->discord_thread_id);
        $this->assertSame(self::NEW_THREAD, Participant::first()->discord_thread_id);
        $posts = $this->discord->posted(self::NEW_THREAD);
        $this->assertCount(1, $posts);
        $this->assertSame('It is back', $posts[0]['embeds'][0]['description']);
        $this->assertNotEmpty($posts[0]['components']);
    }
}
