<?php

namespace Modules\DiscordIntegration\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Discord;
use Modules\DiscordIntegration\Services\Settings;

/**
 * Links the logged-in FreeScout user to their own Discord account.
 */
class AccountController extends Controller
{
    const STATE_KEY = 'discordintegration.oauth_state';

    public function show()
    {
        return view('discordintegration::account', [
            'user'      => auth()->user(),
            'account'   => Account::forUser(auth()->id()),
            'has_login' => Settings::hasLogin(),
        ]);
    }

    public function connect(Request $request)
    {
        if (!Settings::hasLogin()) {
            return $this->back()->with('flash_error', __('Discord login has not been set up yet. Ask an administrator.'));
        }

        // Ties Discord's answer to this browser session, so nobody can finish the link for someone else.
        $state = bin2hex(random_bytes(20));
        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away(config('discordintegration.authorize_url').'?'.http_build_query([
            'response_type' => 'code',
            'client_id'     => Settings::applicationId(),
            'scope'         => 'identify',
            'redirect_uri'  => route('discordintegration.account.callback'),
            'state'         => $state,
            'prompt'        => 'consent',
        ]));
    }

    public function callback(Request $request, Discord $discord)
    {
        $expected = $request->session()->pull(self::STATE_KEY);
        $state = $request->query('state');
        if (!$expected || !is_string($state) || !hash_equals($expected, $state)) {
            return $this->back()->with('flash_error', __('That link has expired. Please try again.'));
        }

        $code = $request->query('code');
        if (!is_string($code) || $code === '') {
            return $this->back()->with('flash_error', __('Discord was not connected because the request was not approved.'));
        }

        try {
            $discord_user = $discord->userFromCode($code, route('discordintegration.account.callback'));
        } catch (DiscordException $e) {
            return $this->back()->with('flash_error', $e->getMessage());
        }

        $linked = Account::where('discord_id', $discord_user['id'])->first();
        if ($linked && $linked->user_id != auth()->id()) {
            if ($linked->user && !$linked->user->isDeleted()) {
                return $this->back()->with('flash_error', __('That Discord account is already linked to another FreeScout user.'));
            }
            $linked->delete();
        }

        Account::updateOrCreate(['user_id' => auth()->id()], [
            'discord_id'   => $discord_user['id'],
            'discord_name' => $discord_user['username'],
        ]);

        return $this->back()->with('flash_success', __('Your Discord account is now linked.'));
    }

    public function disconnect()
    {
        Account::where('user_id', auth()->id())->delete();

        return $this->back()->with('flash_success_floating', __('Your Discord account is no longer linked.'));
    }

    protected function back()
    {
        return redirect()->route('discordintegration.account');
    }
}
