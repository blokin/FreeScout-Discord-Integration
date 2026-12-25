<?php

namespace Modules\DiscordIntegration\Tests;

use App\Mailbox;
use App\Option;
use App\User;
use Modules\DiscordIntegration\Entities\Channel;
use Modules\DiscordIntegration\Services\Permissions;
use Modules\DiscordIntegration\Services\Settings;

class SettingsTest extends ModuleTestCase
{
    const ROLE = '100000000000000020';

    protected function setUp(): void
    {
        parent::setUp();
        $this->discord->answers = [
            '/users/@me'        => ['id' => self::BOT, 'username' => 'helper'],
            '/users/@me/guilds' => [['id' => self::SERVER, 'name' => 'My Server']],
            '/guilds/'.self::SERVER.'/channels' => [
                ['id' => self::CHANNEL, 'name' => 'support', 'type' => 0],
                ['id' => '100000000000000077', 'name' => 'a-forum', 'type' => 15],
            ],
            '/channels/'.self::CHANNEL => [
                'id' => self::CHANNEL, 'guild_id' => self::SERVER, 'name' => 'support', 'type' => 0, 'permission_overwrites' => [],
            ],
            '/guilds/'.self::SERVER.'/roles' => [
                ['id' => self::SERVER, 'name' => '@everyone', 'permissions' => (string) Permissions::required()],
                ['id' => self::ROLE, 'name' => 'Helpers', 'permissions' => '0', 'mentionable' => true],
                ['id' => '100000000000000078', 'name' => 'Some Bot', 'permissions' => '0', 'managed' => true],
            ],
            '/guilds/'.self::SERVER.'/members/'.self::BOT => ['roles' => [], 'user' => ['id' => self::BOT]],
            '/applications/'.self::APPLICATION.'/commands' => [],
            '/applications/'.self::APPLICATION.'/guilds/'.self::SERVER.'/commands' => [],
            '/applications/@me' => ['flags' => 1 << 19],
        ];
    }

    public function testOnlyAdminsCanOpenSettings()
    {
        $mailbox = factory(Mailbox::class)->create();
        $this->loginAs();

        $this->get(route('discordintegration.mailbox', ['id' => $mailbox->id]))->assertStatus(403);
        $this->post(route('discordintegration.check'))->assertStatus(403);
    }

    public function testSecretsAreEncryptedHiddenAndKept()
    {
        $this->loginAs(User::ROLE_ADMIN);
        $url = route('settings', ['section' => Settings::SECTION]);

        $page = $this->get($url);
        $this->assertPageShows(self::APPLICATION, $page);
        $this->assertPageHides('bot-token', $page);
        $this->assertPageHides('client-secret', $page);

        // The page sends the asterisks back when a secret was not changed.
        $this->post($url, ['settings' => [
            'discordintegration.application_id' => '100000000000000055',
            'discordintegration.public_key'     => str_repeat('ab', 32),
            'discordintegration.bot_token'      => '*********',
            'discordintegration.client_secret'  => 'new-secret',
        ]])->assertStatus(302);

        Option::$cache = [];
        $this->assertSame('100000000000000055', Settings::applicationId());
        $this->assertSame('bot-token', Settings::botToken());
        $this->assertSame('new-secret', Settings::clientSecret());
        $this->assertNotSame('new-secret', Option::get('discordintegration.client_secret'));
    }

    public function testCheckRegistersCommands()
    {
        $this->loginAs(User::ROLE_ADMIN);
        $this->post(route('discordintegration.check'))->assertSessionHas('flash_success');

        $names = [];
        foreach ($this->discord->calls as $call) {
            if ($call[0] === 'PUT' && $call[1] === '/applications/'.self::APPLICATION.'/guilds/'.self::SERVER.'/commands') {
                $names = array_column($call[2]['json'], 'name');
            }
        }
        $this->assertSame(['login', 'logout', 'status', 'assign', 'unassign', 'add-customer', 'remove-customer'], $names);
    }

    public function testMapsAMailboxToAChannel()
    {
        $mailbox = factory(Mailbox::class)->create();
        $this->loginAs(User::ROLE_ADMIN);
        $url = route('discordintegration.mailbox', ['id' => $mailbox->id]);

        $page = $this->get($url);
        $this->assertPageShows('#support', $page);
        $this->assertPageHides('a-forum', $page);

        $this->post($url, ['channel_id' => self::CHANNEL, 'enabled' => 1])->assertSessionMissing('flash_error')->assertSessionMissing('flash_warning');

        $this->assertSame(self::CHANNEL, Channel::forMailbox($mailbox->id)->channel_id);
        $this->assertSame(self::SERVER, Channel::forMailbox($mailbox->id)->guild_id);

        $this->post($url, ['channel_id' => '']);
        $this->assertNull(Channel::forMailbox($mailbox->id));
    }

    public function testChoosesARoleToPing()
    {
        $mailbox = factory(Mailbox::class)->create();
        $this->loginAs(User::ROLE_ADMIN);
        $url = route('discordintegration.mailbox', ['id' => $mailbox->id]);

        $page = $this->get($url);
        $this->assertPageShows('@Helpers', $page);
        $this->assertPageHides('@everyone', $page);
        $this->assertPageHides('Some Bot', $page);

        // Neither @everyone nor a role from elsewhere is accepted.
        foreach ([self::SERVER, '100000000000000099'] as $wrong) {
            $this->post($url, ['channel_id' => self::CHANNEL, 'ping_role_id' => $wrong])->assertSessionHas('flash_error');
        }
        $this->assertNull(Channel::forMailbox($mailbox->id));

        $data = ['channel_id' => self::CHANNEL, 'ping_role_id' => self::ROLE, 'enabled' => 1];
        $this->post($url, $data)->assertSessionMissing('flash_warning');
        $this->assertSame(self::ROLE, Channel::forMailbox($mailbox->id)->ping_role_id);
        $this->assertPageShows('value="'.self::ROLE.'"  selected', $this->get($url));

        $this->discord->answers['/guilds/'.self::SERVER.'/roles'][1]['mentionable'] = false;
        $this->post($url, $data);
        $this->assertStringContainsString('Helpers', session('flash_warning'));

        $this->post($url, ['ping_role_id' => ''] + $data);
        $this->assertNull(Channel::forMailbox($mailbox->id)->ping_role_id);
    }

    public function testChoosesWhenThreadsAreDeleted()
    {
        $mailbox = factory(Mailbox::class)->create();
        $this->loginAs(User::ROLE_ADMIN);
        $url = route('discordintegration.mailbox', ['id' => $mailbox->id]);
        $data = ['channel_id' => self::CHANNEL, 'enabled' => 1];

        $this->post($url, $data);
        $this->assertNull(Channel::forMailbox($mailbox->id)->delete_after_days);

        $this->post($url, $data + ['delete_closed' => 1, 'delete_after_days' => '7']);
        $this->assertEquals(7, Channel::forMailbox($mailbox->id)->delete_after_days);
        $this->assertPageShows('value="7"  required', $this->get($url));

        foreach (['', '0', '-1', 'x'] as $wrong) {
            $this->post($url, $data + ['delete_closed' => 1, 'delete_after_days' => $wrong])->assertSessionHasErrors('delete_after_days');
        }
        $this->assertEquals(7, Channel::forMailbox($mailbox->id)->delete_after_days);

        // The number only counts while the box is ticked.
        $this->post($url, $data + ['delete_after_days' => '7'])->assertSessionMissing('errors');
        $this->assertNull(Channel::forMailbox($mailbox->id)->delete_after_days);
        $this->assertPageShows('value=""  disabled', $this->get($url));
    }

    public function testTwoMailboxesCannotShareAChannel()
    {
        $first = factory(Mailbox::class)->create();
        $second = factory(Mailbox::class)->create();
        $this->loginAs(User::ROLE_ADMIN);

        $this->post(route('discordintegration.mailbox', ['id' => $first->id]), ['channel_id' => self::CHANNEL]);
        $this->post(route('discordintegration.mailbox', ['id' => $second->id]), ['channel_id' => self::CHANNEL])->assertSessionHas('flash_error');

        $this->assertNull(Channel::forMailbox($second->id));
    }

    public function testRejectsForums()
    {
        $mailbox = factory(Mailbox::class)->create();
        $this->loginAs(User::ROLE_ADMIN);
        $this->discord->answers['/channels/'.self::CHANNEL]['type'] = 15;

        $this->post(route('discordintegration.mailbox', ['id' => $mailbox->id]), ['channel_id' => self::CHANNEL])->assertSessionHas('flash_error');

        $this->assertNull(Channel::forMailbox($mailbox->id));
    }

    public function testWarnsAboutMissingPermissions()
    {
        $mailbox = factory(Mailbox::class)->create();
        $this->loginAs(User::ROLE_ADMIN);
        $this->discord->answers['/channels/'.self::CHANNEL]['permission_overwrites'] = [
            ['id' => self::SERVER, 'allow' => '0', 'deny' => (string) Permissions::MANAGE_THREADS],
        ];

        $this->post(route('discordintegration.mailbox', ['id' => $mailbox->id]), ['channel_id' => self::CHANNEL]);

        $this->assertStringContainsString('Manage Threads', session('flash_warning'));
        $this->assertStringNotContainsString('View Channel', session('flash_warning'));
    }

    public function testPermissionOrder()
    {
        $role = '100000000000000050';
        $channel = ['guild_id' => self::SERVER, 'permission_overwrites' => [
            ['id' => self::BOT, 'allow' => (string) Permissions::MANAGE_THREADS, 'deny' => '0'],
            ['id' => $role, 'allow' => '0', 'deny' => (string) Permissions::MANAGE_THREADS],
            ['id' => '100000000000000060', 'allow' => '0', 'deny' => (string) Permissions::required()],
        ]];
        $member = ['roles' => [$role], 'user' => ['id' => self::BOT]];
        $roles = [['id' => self::SERVER, 'permissions' => (string) Permissions::required()], ['id' => $role, 'permissions' => '0']];

        // The bot's own overwrite wins over its role's, and other roles' overwrites are ignored.
        $this->assertSame([], Permissions::missing($channel, $roles, $member));

        $channel['permission_overwrites'][0]['allow'] = '0';
        $this->assertSame(['Manage Threads'], Permissions::missing($channel, $roles, $member));

        $roles[1]['permissions'] = (string) Permissions::ADMINISTRATOR;
        $this->assertSame([], Permissions::missing($channel, $roles, $member));
    }
}
