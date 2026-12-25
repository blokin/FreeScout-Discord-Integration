<?php

namespace Modules\DiscordIntegration\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Modules\DiscordIntegration\Exceptions\DiscordException;

/**
 * Calls Discord's HTTP API.
 */
class Discord
{
    const CHANNEL_TEXT = 0;
    const THREAD_PRIVATE = 12;
    // Verified bots have the first flag, all others the second.
    const FLAG_MESSAGE_CONTENT = 1 << 18;
    const FLAG_MESSAGE_CONTENT_LIMITED = 1 << 19;
    const PAGE = 100;
    const WEEK_IN_MINUTES = 10080;

    /**
     * The bot's own Discord user.
     */
    public function bot()
    {
        return $this->asBot('GET', '/users/@me');
    }

    /**
     * Text channels and roles in every server the bot was added to, grouped by server name.
     *
     * @return array [server name => ['channels' => [ID => name], 'roles' => [ID => name]]]
     */
    public function servers()
    {
        $servers = [];
        foreach ($this->asBot('GET', '/users/@me/guilds') as $guild) {
            $channels = [];
            foreach ($this->asBot('GET', '/guilds/'.$guild['id'].'/channels') as $channel) {
                if ($channel['type'] === self::CHANNEL_TEXT) {
                    $channels[$channel['id']] = $channel['name'];
                }
            }
            asort($channels);
            // Two servers can share a name.
            $label = isset($servers[$guild['name']]) ? $guild['name'].' ('.$guild['id'].')' : $guild['name'];
            $servers[$label] = [
                'channels' => $channels,
                'roles'    => array_column($this->pingableRoles($guild['id'], $this->roles($guild['id'])), 'name', 'id'),
            ];
        }

        return $servers;
    }

    public function channel($channel_id)
    {
        return $this->asBot('GET', '/channels/'.$channel_id);
    }

    public function roles($guild_id)
    {
        return $this->asBot('GET', '/guilds/'.$guild_id.'/roles');
    }

    /**
     * The roles that can be chosen for pings: not @everyone, nor the roles that belong to bots.
     */
    public function pingableRoles($guild_id, array $roles)
    {
        return array_filter($roles, function ($role) use ($guild_id) {
            // The @everyone role has the same ID as the server.
            return $role['id'] !== $guild_id && empty($role['managed']);
        });
    }

    /**
     * The bot as a member of a server, with its roles.
     */
    public function botMember($guild_id)
    {
        return $this->asBot('GET', '/guilds/'.$guild_id.'/members/'.$this->bot()['id']);
    }

    /**
     * Start a private thread that only invited people and staff can see.
     */
    public function createPrivateThread($channel_id, $name)
    {
        return $this->asBot('POST', '/channels/'.$channel_id.'/threads', ['json' => [
            'name'                  => $name,
            'type'                  => self::THREAD_PRIVATE,
            // Only staff may add people.
            'invitable'             => false,
            'auto_archive_duration' => self::WEEK_IN_MINUTES,
        ]]);
    }

    public function addToThread($thread_id, $discord_id)
    {
        $this->asBot('PUT', '/channels/'.$thread_id.'/thread-members/'.$discord_id);
    }

    public function removeFromThread($thread_id, $discord_id)
    {
        $this->asBot('DELETE', '/channels/'.$thread_id.'/thread-members/'.$discord_id);
    }

    public function updateThread($thread_id, array $changes)
    {
        $this->asBot('PATCH', '/channels/'.$thread_id, ['json' => $changes]);
    }

    public function deleteThread($thread_id)
    {
        $this->asBot('DELETE', '/channels/'.$thread_id);
    }

    /**
     * Post a message. Posting the same $key again within a few minutes does not create a duplicate.
     *
     * @param array $files FreeScout attachments
     */
    public function post($channel_id, array $message, $key, array $files = [])
    {
        $message += [
            'nonce'            => $key,
            'enforce_nonce'    => true,
            // Text in a ticket must never ping anyone. A message can name the people or roles it may ping.
            'allowed_mentions' => ['parse' => []],
        ];
        if (!$files) {
            return $this->asBot('POST', '/channels/'.$channel_id.'/messages', ['json' => $message]);
        }

        $body = [['name' => 'payload_json', 'contents' => json_encode($message), 'headers' => ['Content-Type' => 'application/json']]];
        foreach (array_values($files) as $i => $file) {
            $body[] = ['name' => 'files['.$i.']', 'contents' => $file->getFileContents(), 'filename' => $file->file_name];
        }

        return $this->asBot('POST', '/channels/'.$channel_id.'/messages', ['multipart' => $body]);
    }

    /**
     * All threads in a server that are not archived. Writing in an archived thread reopens it.
     */
    public function activeThreads($guild_id)
    {
        return $this->asBot('GET', '/guilds/'.$guild_id.'/threads/active')['threads'];
    }

    /**
     * Up to PAGE messages that follow a message, oldest first.
     */
    public function messagesAfter($channel_id, $message_id)
    {
        $messages = $this->asBot('GET', '/channels/'.$channel_id.'/messages', ['query' => ['after' => $message_id, 'limit' => self::PAGE]]);
        usort($messages, function ($a, $b) {
            return (int) $a['id'] <=> (int) $b['id'];
        });

        return $messages;
    }

    public function react($channel_id, $message_id, $emoji)
    {
        $this->asBot('PUT', '/channels/'.$channel_id.'/messages/'.$message_id.'/reactions/'.rawurlencode($emoji).'/@me');
    }

    /**
     * Settings from the Discord Developer Portal.
     */
    public function application()
    {
        return $this->asBot('GET', '/applications/@me');
    }

    /**
     * Whether Message Content Intent is on. Discord sends the bot empty messages without it.
     */
    public function canReadMessages()
    {
        $flags = (int) ($this->application()['flags'] ?? 0);

        return (bool) ($flags & (self::FLAG_MESSAGE_CONTENT | self::FLAG_MESSAGE_CONTENT_LIMITED));
    }

    /**
     * Create or update the slash commands in every server the bot was added to. Commands that belong to a
     * server show up at once, while Discord apps can be slow to notice commands that work everywhere.
     */
    public function registerCommands()
    {
        $commands = [
            'login'           => [__('Link your FreeScout account')],
            'logout'          => [__('Unlink your FreeScout account')],
            'status'          => [__('Change the status of this ticket'), [
                'type' => 4, 'name' => 'status', 'description' => __('The new status'), 'required' => true,
                'choices' => array_map(function ($status, $name) {
                    return ['name' => $name, 'value' => $status];
                }, array_keys(Formatter::statuses()), Formatter::statuses()),
            ]],
            'assign'          => [__('Assign this ticket to yourself or someone else'), [
                'type' => 6, 'name' => 'person', 'description' => __('Leave empty to take the ticket yourself'), 'required' => false,
            ]],
            'unassign'        => [__('Remove the assignee of this ticket')],
            'add-customer'    => [__('Let a customer read and answer this ticket'), [
                'type' => 6, 'name' => 'person', 'description' => __('They can read the whole thread'), 'required' => true,
            ]],
            'remove-customer' => [__('Remove a customer from this ticket'), [
                'type' => 6, 'name' => 'person', 'description' => __('Who to remove'), 'required' => true,
            ]],
        ];
        $list = [];
        foreach ($commands as $name => $command) {
            $list[] = [
                'name'        => $name,
                'type'        => 1,
                'description' => $command[0],
                'options'     => array_slice($command, 1),
                // Hidden from people who can't manage threads.
                'default_member_permissions' => (string) Permissions::MANAGE_THREADS,
            ];
        }

        $application = '/applications/'.Settings::applicationId();
        foreach ($this->asBot('GET', '/users/@me/guilds') as $guild) {
            $this->asBot('PUT', $application.'/guilds/'.$guild['id'].'/commands', ['json' => $list]);
        }
        // Versions before 0.5.0 made commands for all servers, which would now show up twice.
        $this->asBot('PUT', $application.'/commands', ['json' => []]);
    }

    /**
     * Swap the code from Discord's approval page for the account of the person who approved it.
     */
    public function userFromCode($code, $redirect_uri)
    {
        $token = $this->request('POST', '/oauth2/token', [
            'auth'        => [Settings::applicationId(), Settings::clientSecret()],
            'form_params' => [
                'grant_type'   => 'authorization_code',
                'code'         => $code,
                'redirect_uri' => $redirect_uri,
            ],
        ]);

        return $this->request('GET', '/users/@me', [
            'headers' => ['Authorization' => 'Bearer '.$token['access_token']],
        ]);
    }

    /**
     * Download a file that someone attached to a message.
     */
    public function download($url, $path)
    {
        try {
            (new Client())->request('GET', $url, \Helper::setGuzzleDefaultOptions(['sink' => $path]));
        } catch (GuzzleException $e) {
            $status = $e instanceof RequestException && $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;
            throw new DiscordException(__('Could not download a file from Discord (:status)', ['status' => $status]), $status, $e);
        }
    }

    protected function asBot($method, $path, array $options = [])
    {
        $options['headers']['Authorization'] = 'Bot '.Settings::botToken();

        return $this->request($method, $path, $options);
    }

    protected function request($method, $path, array $options = [])
    {
        $options['headers']['User-Agent'] = 'DiscordBot (https://github.com/blokin/FreeScout-Discord-Integration, 1.0.0)';
        $options['http_errors'] = false;
        $url = rtrim(config('discordintegration.api_url'), '/').$path;

        try {
            $response = (new Client())->request($method, $url, \Helper::setGuzzleDefaultOptions($options));
        } catch (GuzzleException $e) {
            throw new DiscordException(__('Could not reach Discord: :error', ['error' => $e->getMessage()]), 0, $e);
        }

        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true);

        if ($status < 200 || $status >= 300) {
            $reason = $data['message'] ?? $data['error_description'] ?? $data['error'] ?? $response->getReasonPhrase();
            $exception = new DiscordException(__('Discord returned an error: :error', ['error' => $reason.' ('.$status.')']), $status);
            $exception->retry_after = (int) ceil($data['retry_after'] ?? 0);
            throw $exception;
        }

        return $data;
    }
}
