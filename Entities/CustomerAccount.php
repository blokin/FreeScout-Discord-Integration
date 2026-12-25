<?php

namespace Modules\DiscordIntegration\Entities;

use App\Customer;
use Illuminate\Database\Eloquent\Model;

/**
 * The FreeScout customer behind a Discord account, set once they have confirmed their email address.
 */
class CustomerAccount extends Model
{
    protected $table = 'discordintegration_customers';

    protected $fillable = ['discord_id', 'customer_id', 'email'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public static function forDiscord($discord_id)
    {
        return self::where('discord_id', (string) $discord_id)->first();
    }
}
