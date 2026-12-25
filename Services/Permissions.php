<?php

namespace Modules\DiscordIntegration\Services;

/**
 * Works out what the bot may do in a channel.
 *
 * @see https://docs.discord.com/developers/topics/permissions
 */
class Permissions
{
    const ADMINISTRATOR = 1 << 3;
    const MENTION_EVERYONE = 1 << 17;
    const MANAGE_THREADS = 1 << 34;

    // Everything the bot needs in a mailbox's channel.
    const REQUIRED = [
        'Add Reactions'            => 1 << 6,
        'View Channel'             => 1 << 10,
        'Send Messages'            => 1 << 11,
        'Embed Links'              => 1 << 14,
        'Attach Files'             => 1 << 15,
        'Read Message History'     => 1 << 16,
        'Manage Threads'           => self::MANAGE_THREADS,
        'Create Private Threads'   => 1 << 36,
        'Send Messages in Threads' => 1 << 38,
    ];

    public static function required()
    {
        return array_sum(self::REQUIRED);
    }

    /**
     * Names of the required permissions that the bot does not have.
     *
     * @param array $channel Channel object, with permission_overwrites
     * @param array $roles   All roles of the server
     * @param array $member  The bot's member object in the server
     */
    public static function missing(array $channel, array $roles, array $member)
    {
        $granted = self::inChannel($channel, $roles, $member);
        $missing = [];
        foreach (self::REQUIRED as $name => $bit) {
            if (!($granted & $bit)) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * Whether a ping from the bot notifies the role. Otherwise Discord shows the name without notifying anyone.
     */
    public static function canPing(array $role, array $channel, array $roles, array $member)
    {
        return !empty($role['mentionable']) || (self::inChannel($channel, $roles, $member) & self::MENTION_EVERYONE);
    }

    protected static function inChannel(array $channel, array $roles, array $member)
    {
        $guild_id = $channel['guild_id'];
        // The @everyone role has the same ID as the server.
        $role_ids = array_merge([$guild_id], $member['roles']);

        $granted = 0;
        foreach ($roles as $role) {
            if (in_array($role['id'], $role_ids, true)) {
                $granted |= (int) $role['permissions'];
            }
        }
        if ($granted & self::ADMINISTRATOR) {
            // Every permission.
            return -1;
        }

        $everyone = $role = $own = ['allow' => 0, 'deny' => 0];
        foreach ($channel['permission_overwrites'] ?? [] as $overwrite) {
            $id = $overwrite['id'];
            if ($id === $guild_id) {
                $target = &$everyone;
            } elseif ($id === $member['user']['id']) {
                $target = &$own;
            } elseif (in_array($id, $role_ids, true)) {
                $target = &$role;
            } else {
                continue;
            }
            $target['allow'] |= (int) $overwrite['allow'];
            $target['deny'] |= (int) $overwrite['deny'];
            unset($target);
        }

        foreach ([$everyone, $role, $own] as $level) {
            $granted = ($granted & ~$level['deny']) | $level['allow'];
        }

        return $granted;
    }
}
