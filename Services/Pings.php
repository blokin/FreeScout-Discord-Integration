<?php

namespace Modules\DiscordIntegration\Services;

use App\Thread;
use App\User;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Entities\Participant;

/**
 * Works out who should be notified about a message.
 */
class Pings
{
    /**
     * The part of a Discord message that pings people about a FreeScout message.
     */
    public static function forThread($conversation, $channel, Thread $thread)
    {
        if ((int) $thread->type === Thread::TYPE_CUSTOMER) {
            return self::staff($conversation, $channel);
        }

        $author = Account::forUser($thread->created_by_user_id);
        $users = Participant::where('conversation_id', $conversation->id)->pluck('discord_id')->all();
        $users[] = self::assignee($conversation);

        return self::build(array_diff($users, [$author ? $author->discord_id : null]));
    }

    /**
     * Ping whoever the ticket is assigned to, or the mailbox's role while it is unassigned.
     */
    public static function staff($conversation, $channel)
    {
        if ($conversation->user_id) {
            return self::build([self::assignee($conversation)]);
        }

        return self::build([], [$channel->ping_role_id]);
    }

    protected static function build(array $users, array $roles = [])
    {
        $users = array_values(array_unique(array_filter($users)));
        $roles = array_values(array_filter($roles));
        if (!$users && !$roles) {
            return [];
        }

        $names = array_map(function ($id) {
            return '<@'.$id.'>';
        }, $users);
        foreach ($roles as $id) {
            $names[] = '<@&'.$id.'>';
        }

        return ['content' => implode(' ', $names), 'allowed_mentions' => ['parse' => []] + array_filter(['users' => $users, 'roles' => $roles])];
    }

    protected static function assignee($conversation)
    {
        $user = $conversation->user_id ? User::find($conversation->user_id) : null;
        // A ping also adds the person to the thread, so they must be allowed to see the ticket.
        if (!$user || !$user->isActive() || !$conversation->mailbox->userHasAccess($user->id, $user)) {
            return null;
        }
        $account = Account::forUser($user->id);

        return $account ? $account->discord_id : null;
    }
}
