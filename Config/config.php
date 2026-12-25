<?php

return [
    // Only change these to run the module against a fake Discord while testing.
    'api_url'       => env('DISCORDINTEGRATION_API_URL', 'https://discord.com/api/v10'),
    'authorize_url' => env('DISCORDINTEGRATION_AUTHORIZE_URL', 'https://discord.com/oauth2/authorize'),
];
