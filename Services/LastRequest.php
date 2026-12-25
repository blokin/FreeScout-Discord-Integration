<?php

namespace Modules\DiscordIntegration\Services;

use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Remembers the latest calls to the interactions endpoint and why they failed.
 * Discord only says that the address "could not be verified", so the settings page shows this instead.
 */
class LastRequest
{
    const KEY = 'discordintegration.last_requests';
    const KEEP = 5;

    public static function record(Request $request, $valid)
    {
        $list = self::all();
        array_unshift($list, [
            'time'   => Carbon::now(),
            'result' => $valid ? __('accepted') : self::problem($request),
            'agent'  => mb_substr((string) $request->userAgent(), 0, 60),
        ]);
        \Cache::put(self::KEY, array_slice($list, 0, self::KEEP), Carbon::now()->addDays(7));
    }

    /**
     * Newest first.
     */
    public static function all()
    {
        return \Cache::get(self::KEY, []);
    }

    protected static function problem(Request $request)
    {
        if (Settings::publicKey() === '') {
            return __('rejected, because no public key is saved');
        }
        if (!$request->header('X-Signature-Ed25519') || !$request->header('X-Signature-Timestamp')) {
            return __('rejected, because the signature headers are missing');
        }
        if ($request->getContent() === '') {
            return __('rejected, because the request arrived empty');
        }

        return __('rejected, because the signature does not match the public key');
    }
}
