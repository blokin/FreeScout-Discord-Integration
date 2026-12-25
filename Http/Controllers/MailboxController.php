<?php

namespace Modules\DiscordIntegration\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Mailbox;
use Illuminate\Http\Request;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Discord;
use Modules\DiscordIntegration\Services\Outbox;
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
                $servers = $discord->textChannels();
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

        $request->validate(['channel_id' => 'nullable|digits_between:17,20']);
        $channel_id = (string) $request->channel_id;

        if ($channel_id === '') {
            Channel::where('mailbox_id', $mailbox->id)->delete();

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
            $missing = $discord->missingPermissions($channel);
        } catch (DiscordException $e) {
            return $back->withInput()->with('flash_error', $e->getMessage());
        }

        $mapping = Channel::updateOrCreate(['mailbox_id' => $mailbox->id], [
            'guild_id'     => $channel['guild_id'],
            'channel_id'   => $channel['id'],
            'channel_name' => $channel['name'],
            'enabled'      => (bool) $request->enabled,
        ]);

        $mapping->clearError();
        if ($mapping->enabled) {
            // Try again to send anything that failed before.
            Outbox::retry($mailbox->id);
        }

        if ($missing) {
            $back->with('flash_warning', __('Saved, but the bot still needs these permissions in #:channel: :permissions', [
                'channel'     => $channel['name'],
                'permissions' => implode(', ', $missing),
            ]));
        }

        return $back->with('flash_success_floating', __('Settings updated'));
    }
}
