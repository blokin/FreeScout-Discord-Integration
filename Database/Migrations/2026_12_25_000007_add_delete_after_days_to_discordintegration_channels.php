<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDeleteAfterDaysToDiscordintegrationChannels extends Migration
{
    public function up()
    {
        // How long the thread of a closed ticket stays in Discord. Empty means forever.
        Schema::table('discordintegration_channels', function (Blueprint $table) {
            $table->unsignedSmallInteger('delete_after_days')->nullable();
        });
    }

    public function down()
    {
        Schema::table('discordintegration_channels', function (Blueprint $table) {
            $table->dropColumn('delete_after_days');
        });
    }
}
