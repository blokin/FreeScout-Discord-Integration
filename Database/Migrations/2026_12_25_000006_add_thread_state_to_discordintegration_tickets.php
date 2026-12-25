<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddThreadStateToDiscordintegrationTickets extends Migration
{
    public function up()
    {
        // What the thread looks like in Discord, to avoid needless changes. Discord allows few renames.
        Schema::table('discordintegration_tickets', function (Blueprint $table) {
            $table->string('thread_name', 191)->nullable();
            $table->boolean('archived')->default(false);
        });
    }

    public function down()
    {
        Schema::table('discordintegration_tickets', function (Blueprint $table) {
            $table->dropColumn(['thread_name', 'archived']);
        });
    }
}
