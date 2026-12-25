<?php

namespace Modules\DiscordIntegration\Entities;

use App\Thread;
use Illuminate\Database\Eloquent\Model;

/**
 * A FreeScout message that is waiting to go to Discord, or has been there.
 */
class Message extends Model
{
    const PENDING = 1;
    const SENT = 2;
    // Deleted before it was sent, or refused by Discord.
    const SKIPPED = 3;

    protected $table = 'discordintegration_messages';

    protected $fillable = ['conversation_id', 'thread_id', 'status', 'parts_sent'];

    protected $attributes = ['status' => self::PENDING, 'parts_sent' => 0];

    public function thread()
    {
        return $this->belongsTo(Thread::class);
    }
}
