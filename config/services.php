<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    // Discord Activity (Embedded App SDK). The client ID is public; the
    // secret is only used server-side to exchange OAuth2 codes.
    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'api_url' => env('DISCORD_API_URL', 'https://discord.com/api'),
        // The pomopensource community server. Empty hides every link to it.
        'invite_url' => env('DISCORD_INVITE_URL', 'https://discord.gg/BneAcrHMZK'),
        // Until this day the app calls the server new: it explains why it has
        // few members yet. Empty never does.
        'invite_new_until' => env('DISCORD_INVITE_NEW_UNTIL', '2027-01-31'),
        // The bot in that server, a Discord application of its own. Without
        // its token the app does nothing there.
        'bot_token' => env('DISCORD_BOT_TOKEN'),
        'community_guild_id' => env('DISCORD_COMMUNITY_GUILD_ID', '1558160855739404378'),
        // Public: Discord signs the bot's slash commands with this key.
        'bot_application_id' => env('DISCORD_BOT_APPLICATION_ID', '1585273185400655956'),
        'bot_public_key' => env('DISCORD_BOT_PUBLIC_KEY', 'af84c23f7941eb0b9d665ce4357ec74d386e6f3c3342b06a39c220f58784f3a7'), // gitleaks:allow (public, not a token)
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
