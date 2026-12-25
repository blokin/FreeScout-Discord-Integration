<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDiscordintegrationTicketTables extends Migration
{
    public function up()
    {
        // The private Discord thread of each ticket. A ticket that moves to another mailbox gets a second one.
        Schema::create('discordintegration_tickets', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('conversation_id');
            $table->string('channel_id', 20);
            $table->string('discord_thread_id', 20)->unique();
            $table->timestamps();
            $table->unique(['conversation_id', 'channel_id'], 'discordintegration_tickets_unique');
        });

        // Which FreeScout messages go to Discord, and how far each one got.
        Schema::create('discordintegration_messages', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('conversation_id')->index();
            // FreeScout calls a message a thread.
            $table->unsignedInteger('thread_id')->unique();
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedTinyInteger('parts_sent')->default(0);
            $table->timestamps();
        });

        Schema::table('discordintegration_channels', function (Blueprint $table) {
            $table->string('last_error', 191)->nullable();
            $table->timestamp('last_error_at')->nullable();
        });
    }

    public function down()
    {
        Schema::table('discordintegration_channels', function (Blueprint $table) {
            $table->dropColumn(['last_error', 'last_error_at']);
        });
        Schema::dropIfExists('discordintegration_messages');
        Schema::dropIfExists('discordintegration_tickets');
    }
}
