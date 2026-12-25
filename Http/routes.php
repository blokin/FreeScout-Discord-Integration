<?php

Route::group(['middleware' => 'web', 'prefix' => \Helper::getSubdirectory(), 'namespace' => 'Modules\DiscordIntegration\Http\Controllers'], function () {
    Route::group(['middleware' => ['auth', 'roles'], 'roles' => ['admin']], function () {
        Route::post('/discord-integration/check', 'SettingsController@check')->name('discordintegration.check');
        Route::get('/mailbox/discord-integration/{id}', 'MailboxController@edit')->name('discordintegration.mailbox');
        Route::post('/mailbox/discord-integration/{id}', 'MailboxController@save');
        Route::post('/mailbox/discord-integration/{id}/button', 'MailboxController@postButton')->name('discordintegration.mailbox.button');
    });

    // For customers, who don't have a login. The key in the address proves that they got the email.
    Route::get('/discord-integration/confirm/{id}/{key}', 'ConfirmController@show')->name('discordintegration.confirm');
    Route::post('/discord-integration/confirm/{id}/{key}', 'ConfirmController@confirm');

    Route::group(['middleware' => 'auth'], function () {
        Route::get('/discord-integration/account', 'AccountController@show')->name('discordintegration.account');
        Route::post('/discord-integration/account/connect', 'AccountController@connect')->name('discordintegration.account.connect');
        Route::get('/discord-integration/account/callback', 'AccountController@callback')->name('discordintegration.account.callback');
        Route::post('/discord-integration/account/disconnect', 'AccountController@disconnect')->name('discordintegration.account.disconnect');
    });
});

// Called by Discord, so it has no session or CSRF token. The controller checks Discord's signature instead.
Route::group(['middleware' => 'open', 'prefix' => \Helper::getSubdirectory(), 'namespace' => 'Modules\DiscordIntegration\Http\Controllers'], function () {
    Route::post('/discord-integration/interactions', 'InteractionController@handle')->name('discordintegration.interactions');
});
