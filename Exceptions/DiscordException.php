<?php

namespace Modules\DiscordIntegration\Exceptions;

/**
 * A failed call to Discord. The code is the HTTP status, or 0 if Discord could not be reached.
 */
class DiscordException extends \Exception
{
    // Seconds to wait, when Discord says so.
    public $retry_after = 0;

    /**
     * Whether the same request may work later.
     */
    public function isTemporary()
    {
        return in_array($this->getCode(), [0, 429], true) || $this->getCode() >= 500;
    }
}
