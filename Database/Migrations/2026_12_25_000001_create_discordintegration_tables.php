<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDiscordintegrationTables extends Migration
{
    public function up()
    {
        // Which Discord channel each mailbox uses.
        Schema::create('discordintegration_channels', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('mailbox_id')->unique();
            // Discord IDs are 64-bit numbers. They are kept as strings to avoid losing digits.
            $table->string('guild_id', 20);
            $table->string('channel_id', 20)->unique();
            $table->string('channel_name', 191)->default('');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        // Which Discord account each FreeScout user has linked.
        Schema::create('discordintegration_accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->unique();
            $table->string('discord_id', 20)->unique();
            $table->string('discord_name', 191)->default('');
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('discordintegration_accounts');
        Schema::dropIfExists('discordintegration_channels');
    }
}
