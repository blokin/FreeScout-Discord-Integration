<?php

namespace Modules\DiscordTickets\Tests;

use App\Option;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\DiscordTickets\Services\Discord;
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

        Option::set('discordtickets.application_id', self::APPLICATION);
        Option::set('discordtickets.public_key', bin2hex(sodium_crypto_sign_publickey($keys)));
        Option::set('discordtickets.bot_token', encrypt('bot-token'));
        Option::set('discordtickets.client_secret', encrypt('client-secret'));

        $this->discord = new FakeDiscord();
        $this->app->instance(Discord::class, $this->discord);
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
