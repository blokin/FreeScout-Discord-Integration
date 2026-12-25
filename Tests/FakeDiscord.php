<?php

namespace Modules\DiscordIntegration\Tests;

use Modules\DiscordIntegration\Exceptions\DiscordException;
use Modules\DiscordIntegration\Services\Discord;

/**
 * Answers API calls from a list instead of the network, and records them.
 */
class FakeDiscord extends Discord
{
    public $answers = [];
    public $calls = [];

    /**
     * Bodies of the messages posted to a channel or thread.
     */
    public function posted($channel_id)
    {
        $bodies = [];
        foreach ($this->calls as $call) {
            if ($call[0] === 'POST' && $call[1] === '/channels/'.$channel_id.'/messages') {
                $bodies[] = $call[2]['json'] ?? json_decode($call[2]['multipart'][0]['contents'], true);
            }
        }

        return $bodies;
    }

    public function download($url, $path)
    {
        file_put_contents($path, $this->request('GET', $url));
    }

    protected function request($method, $path, array $options = [])
    {
        $this->calls[] = [$method, $path, $options];
        if (!array_key_exists($path, $this->answers)) {
            throw new DiscordException('Unknown Channel (404)', 404);
        }

        $answer = $this->answers[$path];

        return $answer instanceof \Closure ? $answer($options) : $answer;
    }
}
