<?php

Route::group(['middleware' => 'web', 'prefix' => \Helper::getSubdirectory(), 'namespace' => 'Modules\DiscordTickets\Http\Controllers'], function () {
    Route::group(['middleware' => ['auth', 'roles'], 'roles' => ['admin']], function () {
        Route::post('/discord-tickets/check', 'SettingsController@check')->name('discordtickets.check');
        Route::get('/mailbox/discord-tickets/{id}', 'MailboxController@edit')->name('discordtickets.mailbox');
        Route::post('/mailbox/discord-tickets/{id}', 'MailboxController@save');
    });

    Route::group(['middleware' => 'auth'], function () {
        Route::get('/discord-tickets/account', 'AccountController@show')->name('discordtickets.account');
        Route::post('/discord-tickets/account/connect', 'AccountController@connect')->name('discordtickets.account.connect');
        Route::get('/discord-tickets/account/callback', 'AccountController@callback')->name('discordtickets.account.callback');
        Route::post('/discord-tickets/account/disconnect', 'AccountController@disconnect')->name('discordtickets.account.disconnect');
    });
});

// Called by Discord, so it has no session or CSRF token. The controller checks Discord's signature instead.
Route::group(['middleware' => 'open', 'prefix' => \Helper::getSubdirectory(), 'namespace' => 'Modules\DiscordTickets\Http\Controllers'], function () {
    Route::post('/discord-tickets/interactions', 'InteractionController@handle')->name('discordtickets.interactions');
});
