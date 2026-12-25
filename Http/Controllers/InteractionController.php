<?php

namespace Modules\DiscordIntegration\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Services\LastRequest;
use Modules\DiscordIntegration\Services\Settings;
use Modules\DiscordIntegration\Services\Signature;

/**
 * Answers slash commands. Discord must get a reply within 3 seconds.
 */
class InteractionController extends Controller
{
    // Request types.
    const PING = 1;
    const COMMAND = 2;

    // Response types.
    const PONG = 1;
    const MESSAGE = 4;

    // Only the person who used the command sees the reply.
    const FLAG_PRIVATE = 64;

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
            return response()->json(['type' => self::PONG]);
        }

        if ($type === self::COMMAND) {
            $discord_id = $interaction['member']['user']['id'] ?? $interaction['user']['id'] ?? '';
            switch ($interaction['data']['name'] ?? '') {
                case 'login':
                    return $this->login($discord_id);
                case 'logout':
                    return $this->logout($discord_id);
            }
        }

        return $this->reply(__('Sorry, this is not supported yet.'));
    }

    protected function login($discord_id)
    {
        $user = Account::findActiveUser($discord_id);
        if ($user) {
            return $this->reply(__('You are already linked to FreeScout as :name. Use /logout to unlink.', ['name' => $user->getFullName()]));
        }

        return $this->reply(__('Log in to FreeScout and connect your Discord account there. Never type your password in Discord.'), [[
            'type'       => 1,
            'components' => [[
                'type'  => 2,
                'style' => 5,
                'label' => __('Open FreeScout'),
                'url'   => route('discordintegration.account'),
            ]],
        ]]);
    }

    protected function logout($discord_id)
    {
        $deleted = Account::where('discord_id', $discord_id)->delete();

        return $this->reply($deleted
            ? __('Your Discord account is no longer linked to FreeScout.')
            : __('Your Discord account is not linked to FreeScout.'));
    }

    protected function reply($text, array $components = [])
    {
        return response()->json(['type' => self::MESSAGE, 'data' => [
            'content'          => $text,
            'flags'            => self::FLAG_PRIVATE,
            'components'       => $components,
            'allowed_mentions' => ['parse' => []],
        ]]);
    }
}
