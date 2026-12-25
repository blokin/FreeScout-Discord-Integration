<?php

namespace Modules\DiscordIntegration\Tests;

use App\User;
use Modules\DiscordIntegration\Entities\Account;
use Modules\DiscordIntegration\Services\LastRequest;

class InteractionTest extends ModuleTestCase
{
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

    protected function command($name)
    {
        return $this->send(['type' => 2, 'data' => ['name' => $name], 'member' => ['user' => ['id' => self::PERSON]]]);
    }

    public function testAnswersPing()
    {
        $this->send(['type' => 1])->assertStatus(200)->assertExactJson(['type' => 1]);
    }

    public function testRejectsBadSignatures()
    {
        $this->send(['type' => 1], ['HTTP_X_SIGNATURE_ED25519' => str_repeat('0', 128)])->assertStatus(401);
        $this->send(['type' => 1], ['HTTP_X_SIGNATURE_ED25519' => 'nonsense'])->assertStatus(401);
        $this->send(['type' => 1], ['HTTP_X_SIGNATURE_ED25519' => ''])->assertStatus(401);
        // The signature covers the timestamp too.
        $this->send(['type' => 1], ['HTTP_X_SIGNATURE_TIMESTAMP' => '1700000001'])->assertStatus(401);
    }

    public function testExplainsWhyARequestFailed()
    {
        $this->send(['type' => 1]);
        $this->send(['type' => 1], ['HTTP_X_SIGNATURE_ED25519' => str_repeat('0', 128)]);
        $this->send(['type' => 1], ['HTTP_X_SIGNATURE_ED25519' => '']);

        $results = array_column(LastRequest::all(), 'result');
        $this->assertCount(3, $results);
        $this->assertStringContainsString('headers are missing', $results[0]);
        $this->assertStringContainsString('does not match', $results[1]);
        $this->assertSame('accepted', $results[2]);
    }

    public function testRejectsEverythingWithoutAPublicKey()
    {
        \App\Option::set('discordintegration.public_key', '');
        $this->send(['type' => 1])->assertStatus(401);
    }

    public function testLoginSendsAPrivateLink()
    {
        $data = $this->command('login')->assertStatus(200)->json()['data'];

        $this->assertSame(64, $data['flags']);
        $this->assertSame(route('discordintegration.account'), $data['components'][0]['components'][0]['url']);
    }

    public function testLoginNamesTheLinkedUser()
    {
        $user = factory(User::class)->create();
        Account::create(['user_id' => $user->id, 'discord_id' => self::PERSON]);

        $this->assertStringContainsString($user->getFullName(), $this->command('login')->json()['data']['content']);
    }

    public function testDisabledUserIsNotTreatedAsLinked()
    {
        $user = factory(User::class)->create();
        Account::create(['user_id' => $user->id, 'discord_id' => self::PERSON]);
        $user->status = User::STATUS_DISABLED;
        $user->save();

        $this->assertNull(Account::findActiveUser(self::PERSON));
    }

    public function testLogoutUnlinksOnlyThatAccount()
    {
        $user = factory(User::class)->create();
        $other = factory(User::class)->create();
        Account::create(['user_id' => $user->id, 'discord_id' => self::PERSON]);
        Account::create(['user_id' => $other->id, 'discord_id' => '100000000000000099']);

        $this->command('logout')->assertStatus(200);

        $this->assertNull(Account::forUser($user->id));
        $this->assertNotNull(Account::forUser($other->id));
    }
}
