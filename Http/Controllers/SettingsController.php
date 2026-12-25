<?php

namespace Modules\DiscordIntegration\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Discord;
use Modules\DiscordIntegration\Services\Settings;

class SettingsController extends Controller
{
    /**
     * Test the saved bot token and set up the slash commands.
     */
    public function check(Discord $discord)
    {
        $back = redirect()->route('settings', ['section' => Settings::SECTION]);

        if (!Settings::hasBot()) {
            return $back->with('flash_error', __('Save the application ID and bot token first.'));
        }

        try {
            $bot = $discord->bot();
            $discord->registerCommands();
            $can_read = $discord->canReadMessages();
        } catch (DiscordException $e) {
            return $back->with('flash_error', $e->getMessage());
        }

        if (!$can_read) {
            $back->with('flash_warning', __('Turn on Message Content Intent on the Bot page of the Discord Developer Portal. Without it, the bot cannot read messages.'));
        }

        return $back->with('flash_success', __('Connected to Discord as :name. Its commands, such as /login and /status, are ready.', ['name' => $bot['username']]));
    }
}
