<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddLastMessageToDiscordintegrationTickets extends Migration
{
    public function up()
    {
        // The newest Discord message that was already handled. Empty means "start with messages written from now on".
        Schema::table('discordintegration_tickets', function (Blueprint $table) {
            $table->string('last_message_id', 20)->nullable();
        });
    }

    public function down()
    {
        Schema::table('discordintegration_tickets', function (Blueprint $table) {
            $table->dropColumn('last_message_id');
        });
    }
}
