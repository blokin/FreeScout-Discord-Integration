<?php

namespace Modules\DiscordIntegration\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Services\Buttons;
use Modules\DiscordIntegration\Services\CustomerInteractions;
use Modules\DiscordIntegration\Services\LastRequest;
use Modules\DiscordIntegration\Services\Reply;
use Modules\DiscordIntegration\Services\Settings;
use Modules\DiscordIntegration\Services\Signature;
use Modules\DiscordIntegration\Services\StaffInteractions;

/**
 * Answers slash commands, buttons and forms. Discord must get a reply within 3 seconds.
 */
class InteractionController extends Controller
{
    // Request types.
    const PING = 1;
    const COMMAND = 2;
    const BUTTON = 3;
    const FORM = 5;

    protected $customers;
    protected $staff;

    public function __construct(CustomerInteractions $customers, StaffInteractions $staff)
    {
        $this->customers = $customers;
        $this->staff = $staff;
    }

    public function handle(Request $request)
    {
        $body = $request->getContent();
        $timestamp = (string) $request->header('X-Signature-Timestamp');
        $signature = $request->header('X-Signature-Ed25519');

        $valid = Signature::isValid($body, $timestamp, $signature, Settings::publicKey());
        LastRequest::record($request, $valid);

        if (!$valid) {
            return response('Invalid request signature', 401);
        }

        $interaction = json_decode($body, true);
        $type = $interaction['type'] ?? null;

        if ($type === self::PING) {
            return response()->json(['type' => Reply::PONG]);
        }

        if ($type === self::COMMAND) {
            $discord_id = $interaction['member']['user']['id'] ?? $interaction['user']['id'] ?? '';
            $name = $interaction['data']['name'] ?? '';
            if (in_array($name, StaffInteractions::COMMANDS, true)) {
                return $this->staff->handle($name, $interaction['data']['options'][0]['value'] ?? '', $interaction);
            }
            switch ($name) {
                case 'login':
                    return $this->login($discord_id);
                case 'logout':
                    return $this->logout($discord_id);
            }
        }

        $button = explode(':', $interaction['data']['custom_id'] ?? '');
        if ($type === self::BUTTON && $button[0] === Buttons::STATUS) {
            return $this->staff->handle('status', $button[1], $interaction);
        }

        if ($type === self::BUTTON || $type === self::FORM) {
            return $this->customers->handle($interaction);
        }

        return Reply::text(__('Sorry, this is not supported yet.'));
    }

    protected function login($discord_id)
    {
        $user = Account::findActiveUser($discord_id);
        if ($user) {
            return Reply::text(__('You are already linked to FreeScout as :name. Use /logout to unlink.', ['name' => $user->getFullName()]));
        }

        return Reply::text(__('Log in to FreeScout and connect your Discord account there. Never type your password in Discord.'), Buttons::row([
            'style' => 5,
            'label' => __('Open FreeScout'),
            'url'   => route('discordintegration.account'),
        ]));
    }

    protected function logout($discord_id)
    {
        $deleted = Account::where('discord_id', $discord_id)->delete();

        return Reply::text($deleted
            ? __('Your Discord account is no longer linked to FreeScout.')
            : __('Your Discord account is not linked to FreeScout.'));
    }
}
