<?php

namespace Modules\DiscordIntegration\Console;

use Illuminate\Console\Command;
use Modules\DiscordIntegration\Entities\TicketRequest;
use Modules\DiscordIntegration\Services\Inbox;

class SyncMessages extends Command
{
    protected $signature = 'discordintegration:sync';

    protected $description = 'Add new Discord messages to their FreeScout tickets';

    public function handle(Inbox $inbox)
    {
        $inbox->sync();
        TicketRequest::where('expires_at', '<', now())->delete();
    }
}
