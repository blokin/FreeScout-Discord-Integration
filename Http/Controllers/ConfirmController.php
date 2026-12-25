<?php

namespace Modules\DiscordIntegration\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\DiscordIntegration\Entities\TicketRequest;
use Modules\DiscordIntegration\Services\CustomerDesk;

/**
 * The page behind the link in the confirmation email.
 */
class ConfirmController extends Controller
{
    /**
     * Opening the link changes nothing, because some email programs open every link to scan it.
     */
    public function show($id, $key)
    {
        return $this->page(TicketRequest::findByKey($id, $key));
    }

    public function confirm($id, $key, CustomerDesk $desk)
    {
        $request = TicketRequest::findByKey($id, $key);

        return $this->page(null, $request && $desk->confirm($request));
    }

    protected function page($request, $done = false)
    {
        return response()->view('discordintegration::confirm', ['ticket_request' => $request, 'done' => $done])
            // The address contains the key, so don't pass it on to other sites.
            ->header('Referrer-Policy', 'no-referrer');
    }
}
