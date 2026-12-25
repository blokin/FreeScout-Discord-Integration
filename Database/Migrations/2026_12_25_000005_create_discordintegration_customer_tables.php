<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDiscordintegrationCustomerTables extends Migration
{
    public function up()
    {
        // Discord accounts whose owner confirmed the email address of a FreeScout customer.
        Schema::create('discordintegration_customers', function (Blueprint $table) {
            $table->increments('id');
            $table->string('discord_id', 20)->unique();
            $table->unsignedInteger('customer_id')->index();
            $table->string('email', 191);
            $table->timestamps();
        });

        // Tickets that wait until the customer confirms their email address.
        Schema::create('discordintegration_requests', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('mailbox_id');
            $table->string('discord_id', 20);
            $table->string('discord_name', 191);
            $table->string('email', 191);
            $table->string('subject', 191);
            $table->text('body');
            $table->boolean('email_replies')->default(false);
            $table->unsignedTinyInteger('emails_sent')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        // Customers who can see a ticket in Discord.
        Schema::create('discordintegration_participants', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('conversation_id');
            $table->unsignedInteger('customer_id')->index();
            $table->string('discord_id', 20);
            $table->boolean('email_replies')->default(false);
            // The Discord thread they were added to.
            $table->string('discord_thread_id', 20)->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'discord_id'], 'discordintegration_participants_unique');
        });
    }

    public function down()
    {
        Schema::dropIfExists('discordintegration_participants');
        Schema::dropIfExists('discordintegration_requests');
        Schema::dropIfExists('discordintegration_customers');
    }
}
