<?php

namespace Modules\DiscordIntegration\Tests;

use App\Option;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\DiscordIntegration\Services\Discord;
use Tests\TestCase;

abstract class ModuleTestCase extends TestCase
{
    use DatabaseTransactions;

    const SERVER = '100000000000000001';
    const CHANNEL = '100000000000000002';
    const BOT = '100000000000000003';
    const PERSON = '100000000000000004';
    const APPLICATION = '100000000000000005';

    protected $discord;
    protected $signing_key;

    protected function setUp(): void
    {
        parent::setUp();
        Option::$cache = [];

        $keys = sodium_crypto_sign_keypair();
        $this->signing_key = sodium_crypto_sign_secretkey($keys);

        Option::set('discordintegration.application_id', self::APPLICATION);
        Option::set('discordintegration.public_key', bin2hex(sodium_crypto_sign_publickey($keys)));
        Option::set('discordintegration.bot_token', encrypt('bot-token'));
        Option::set('discordintegration.client_secret', encrypt('client-secret'));

        $this->discord = new FakeDiscord();
        $this->app->instance(Discord::class, $this->discord);
    }

    /**
     * Call the interactions address the way Discord does.
     */
    protected function send(array $payload, array $headers = [])
    {
        $body = json_encode($payload);
        $headers += [
            'HTTP_X_SIGNATURE_TIMESTAMP' => '1700000000',
            'HTTP_X_SIGNATURE_ED25519'   => bin2hex(sodium_crypto_sign_detached('1700000000'.$body, $this->signing_key)),
            'CONTENT_TYPE'               => 'application/json',
        ];

        return $this->call('POST', route('discordintegration.interactions'), [], [], [], $headers, $body);
    }

    protected function loginAs($role = User::ROLE_USER)
    {
        $user = factory(User::class)->create(['role' => $role]);
        $this->actingAs($user)->withSession(['password_hash' => $user->getAuthPassword()]);

        return $user;
    }

    protected function assertPageShows($text, $response)
    {
        $this->assertStringContainsString($text, $response->assertStatus(200)->getContent());
    }

    protected function assertPageHides($text, $response)
    {
        $this->assertStringNotContainsString($text, $response->assertStatus(200)->getContent());
    }
}
