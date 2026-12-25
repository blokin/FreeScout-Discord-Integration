<?php

namespace Modules\DiscordIntegration\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Mailbox;
use Illuminate\Http\Request;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Entities\Ticket;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Buttons;
use Modules\DiscordIntegration\Services\Discord;
use Modules\DiscordIntegration\Services\Outbox;
use Modules\DiscordIntegration\Services\Permissions;
use Modules\DiscordIntegration\Services\Settings;

class MailboxController extends Controller
{
    public function edit($id, Discord $discord)
    {
        $mailbox = Mailbox::findOrFail($id);
        $servers = [];
        $error = '';

        if (Settings::hasBot()) {
            try {
                $servers = $discord->servers();
            } catch (DiscordException $e) {
                $error = $e->getMessage();
            }
        }

        return view('discordintegration::mailbox', [
            'mailbox' => $mailbox,
            'channel' => Channel::forMailbox($mailbox->id),
            'has_bot' => Settings::hasBot(),
            'servers' => $servers,
            'error'   => $error,
        ]);
    }

    public function save($id, Request $request, Discord $discord)
    {
        $mailbox = Mailbox::findOrFail($id);
        $back = redirect()->route('discordintegration.mailbox', ['id' => $mailbox->id]);

        $request->validate([
            'channel_id'        => 'nullable|digits_between:17,20',
            'ping_role_id'      => 'nullable|digits_between:17,20',
            'delete_after_days' => 'required_with:delete_closed|nullable|integer|between:1,3650',
        ], [
            'delete_after_days.required_with' => __('Enter the number of days.'),
        ]);
        $channel_id = (string) $request->channel_id;

        if ($channel_id === '') {
            $old = Channel::forMailbox($mailbox->id);
            if ($old) {
                Ticket::skipUnread($old->channel_id);
                $old->delete();
            }

            return $back->with('flash_success_floating', __('Settings updated'));
        }

        $taken = Channel::where('channel_id', $channel_id)->where('mailbox_id', '!=', $mailbox->id)->first();
        if ($taken) {
            // The other mailbox may have been deleted since.
            $other = Mailbox::find($taken->mailbox_id);
            if ($other) {
                return $back->withInput()->with('flash_error', __('That channel is already used by the :name mailbox.', ['name' => $other->name]));
            }
            $taken->delete();
        }

        try {
            $channel = $discord->channel($channel_id);
            if (($channel['type'] ?? null) !== Discord::CHANNEL_TEXT) {
                return $back->withInput()->with('flash_error', __('Choose a regular text channel. Private threads do not work in forums.'));
            }
            $roles = $discord->roles($channel['guild_id']);
            $member = $discord->botMember($channel['guild_id']);
        } catch (DiscordException $e) {
            return $back->withInput()->with('flash_error', $e->getMessage());
        }

        $role = null;
        if ($request->ping_role_id) {
            $role = array_column($discord->pingableRoles($channel['guild_id'], $roles), null, 'id')[$request->ping_role_id] ?? null;
            if (!$role) {
                return $back->withInput()->with('flash_error', __('Choose a role from the same Discord server as the channel.'));
            }
        }

        $mapping = Channel::updateOrCreate(['mailbox_id' => $mailbox->id], [
            'guild_id'          => $channel['guild_id'],
            'channel_id'        => $channel['id'],
            'channel_name'      => $channel['name'],
            'enabled'           => (bool) $request->enabled,
            'ping_role_id'      => $role['id'] ?? null,
            'ping_role_name'    => $role['name'] ?? null,
            'delete_after_days' => $request->delete_closed ? $request->delete_after_days : null,
        ]);

        $mapping->clearError();
        if ($mapping->enabled) {
            // Try again to send anything that failed before.
            Outbox::retry($mailbox->id);
        } else {
            Ticket::skipUnread($mapping->channel_id);
        }

        $warnings = [];
        $missing = Permissions::missing($channel, $roles, $member);
        if ($missing) {
            $warnings[] = __('Saved, but the bot still needs these permissions in #:channel: :permissions', [
                'channel'     => $channel['name'],
                'permissions' => implode(', ', $missing),
            ]).'.';
        }
        if ($role && !Permissions::canPing($role, $channel, $roles, $member)) {
            $warnings[] = __('Discord will not let the bot ping the :role role yet. In Discord, open Server Settings > Roles > :role and turn on "Allow anyone to @mention this role".', ['role' => $role['name']]);
        }
        if ($warnings) {
            $back->with('flash_warning', implode(' ', $warnings));
        }

        return $back->with('flash_success_floating', __('Settings updated'));
    }

    /**
     * Post the message with the "Open a ticket" button in the mailbox's channel.
     */
    public function postButton($id, Discord $discord)
    {
        $mailbox = Mailbox::findOrFail($id);
        $channel = Channel::where('mailbox_id', $mailbox->id)->firstOrFail();
        $back = redirect()->route('discordintegration.mailbox', ['id' => $mailbox->id]);

        try {
            if (empty($discord->application()['interactions_endpoint_url'])) {
                return $back->with('flash_error', __('The button would not work yet. First save the Interactions Endpoint URL on the General Information page of the Discord Developer Portal.'));
            }
            $discord->post($channel->channel_id, [
                'embeds'     => [[
                    'title'       => __('Need help?'),
                    'description' => __('Open a ticket and we will answer you in a private thread that only you and our staff can see.'),
                ]],
                'components' => Buttons::openTicket($mailbox->id),
            ], uniqid('button-'));
        } catch (DiscordException $e) {
            return $back->with('flash_error', $e->getMessage());
        }

        return $back->with('flash_success', __('The button is now in #:channel. You can pin that message, or delete older ones.', ['channel' => $channel->channel_name]));
    }
}
