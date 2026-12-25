<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPingRoleToDiscordintegrationChannels extends Migration
{
    public function up()
    {
        // The Discord role that is pinged when a customer writes in an unassigned ticket.
        Schema::table('discordintegration_channels', function (Blueprint $table) {
            $table->string('ping_role_id', 20)->nullable();
            $table->string('ping_role_name', 191)->nullable();
        });
    }

    public function down()
    {
        Schema::table('discordintegration_channels', function (Blueprint $table) {
            $table->dropColumn(['ping_role_id', 'ping_role_name']);
        });
    }
}
