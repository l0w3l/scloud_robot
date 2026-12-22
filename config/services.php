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
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'soundcloud' => [
        'client_id' => env('SOUNDCLOUD_CLIENT_ID'),
        'base_url' => env('SOUNDCLOUD_API_BASE_URL', 'https://api-v2.soundcloud.com'),
    ],

    'telegram' => [
        'storage_chat_id' => env('TELEPATH_STORAGE_CHAT_ID'),
        'request_timeout' => (int) env('TELEGRAM_REQUEST_TIMEOUT', 30),
        'upload_timeout' => (int) env('TELEGRAM_UPLOAD_TIMEOUT', 180),
        'custom_emoji' => (bool) env('TELEGRAM_CUSTOM_EMOJI', true),
    ],

];
