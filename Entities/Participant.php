<?php

namespace Modules\DiscordIntegration\Entities;

use App\Customer;
use Illuminate\Database\Eloquent\Model;

/**
 * A customer who can read and answer a ticket in Discord.
 */
class Participant extends Model
{
    protected $table = 'discordintegration_participants';

    protected $fillable = ['conversation_id', 'customer_id', 'discord_id', 'email_replies', 'discord_thread_id'];

    protected $casts = ['email_replies' => 'boolean'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public static function forPerson($conversation_id, $discord_id)
    {
        return self::where('conversation_id', $conversation_id)->where('discord_id', (string) $discord_id)->first();
    }

    /**
     * The participant whose ticket this is, or null if the customer can't see it in Discord.
     */
    public static function owner($conversation)
    {
        return self::where('conversation_id', $conversation->id)->where('customer_id', $conversation->customer_id)
            // One customer can have several Discord accounts. Email them if any of those wants it.
            ->orderBy('email_replies', 'desc')->first();
    }
}
