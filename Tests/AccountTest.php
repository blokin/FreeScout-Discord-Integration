<?php

namespace Modules\DiscordIntegration\Tests;

use App\User;
use Modules\DiscordIntegration\Entities\Account;

class AccountTest extends ModuleTestCase
{
    protected function connect()
    {
        $location = $this->post(route('discordintegration.account.connect'))->assertStatus(302)->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    protected function finish($state, $code = 'good-code')
    {
        return $this->get(route('discordintegration.account.callback').'?'.http_build_query(['state' => $state, 'code' => $code]));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->discord->answers = [
            '/oauth2/token' => ['access_token' => 'person-token'],
            '/users/@me'    => ['id' => self::PERSON, 'username' => 'sam'],
        ];
    }

    public function testGuestsMustLogIn()
    {
        $this->get(route('discordintegration.account'))->assertRedirect(route('login'));
        $this->finish('anything')->assertRedirect(route('login'));
    }

    public function testLinksTheAccountThatApproved()
    {
        $user = $this->loginAs();
        $query = $this->connect();
        $this->assertSame('identify', $query['scope']);
        $this->assertSame(route('discordintegration.account.callback'), $query['redirect_uri']);

        $this->finish($query['state'])->assertSessionHas('flash_success');

        $this->assertSame(self::PERSON, Account::forUser($user->id)->discord_id);
        $this->assertPageShows('sam', $this->get(route('discordintegration.account')));
    }

    public function testRejectsAWrongOrReusedState()
    {
        $user = $this->loginAs();
        $state = $this->connect()['state'];

        $this->finish('wrong')->assertSessionHas('flash_error');
        // The first attempt used the state up.
        $this->finish($state)->assertSessionHas('flash_error');

        $this->assertNull(Account::forUser($user->id));
        $this->assertSame([], $this->discord->calls);
    }

    public function testDoesNotTakeOverSomeoneElsesDiscordAccount()
    {
        $owner = factory(User::class)->create();
        Account::create(['user_id' => $owner->id, 'discord_id' => self::PERSON]);
        $user = $this->loginAs();

        $this->finish($this->connect()['state'])->assertSessionHas('flash_error');

        $this->assertNull(Account::forUser($user->id));
        $this->assertNotNull(Account::forUser($owner->id));
    }

    public function testDisconnect()
    {
        $user = $this->loginAs();
        Account::create(['user_id' => $user->id, 'discord_id' => self::PERSON]);

        $this->post(route('discordintegration.account.disconnect'));

        $this->assertNull(Account::forUser($user->id));
    }
}
