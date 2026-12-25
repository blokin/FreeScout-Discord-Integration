<?php

namespace Modules\DiscordTickets\Tests;

use Modules\DiscordTickets\Exceptions\DiscordException;
use Modules\DiscordTickets\Services\Discord;

/**
 * Answers API calls from a list instead of the network, and records them.
 */
class FakeDiscord extends Discord
{
    public $answers = [];
    public $calls = [];

    protected function request($method, $path, array $options = [])
    {
        $this->calls[] = [$method, $path, $options];
        if (!array_key_exists($path, $this->answers)) {
            throw new DiscordException('Unknown Channel (404)', 404);
        }

        return $this->answers[$path];
    }
}
