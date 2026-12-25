<?php

namespace Modules\DiscordIntegration\Entities;

use App\Mailbox;
use Illuminate\Database\Eloquent\Model;

/**
 * A ticket that waits until the customer confirms their email address.
 */
class TicketRequest extends Model
{
    const HOURS_VALID = 24;

    protected $table = 'discordintegration_requests';

    protected $fillable = ['mailbox_id', 'discord_id', 'discord_name', 'email', 'subject', 'body', 'email_replies', 'emails_sent', 'expires_at'];

    protected $casts = ['email_replies' => 'boolean'];

    protected $dates = ['expires_at'];

    public function mailbox()
    {
        return $this->belongsTo(Mailbox::class);
    }

    public function url()
    {
        return route('discordintegration.confirm', ['id' => $this->id, 'key' => $this->key()]);
    }

    public static function findByKey($id, $key)
    {
        $request = self::where('expires_at', '>', now())->find($id);

        return $request && hash_equals($request->key(), (string) $key) ? $request : null;
    }

    /**
     * Only the person who gets the email knows this. It can't be worked out without FreeScout's app key.
     */
    protected function key()
    {
        return hash_hmac('sha256', implode('|', ['discordintegration.request', $this->id, $this->discord_id, $this->email]), config('app.key'));
    }
}
