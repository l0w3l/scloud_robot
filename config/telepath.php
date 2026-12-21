<?php

use Lowel\Telepath\Enums\ParseModeEnum;

return [
    /*
    |--------------------------------------------------------------------------
    | Telepath Configuration
    |--------------------------------------------------------------------------
    |
    | Here you can set your bot token and other settings for the Telepath package.
    |
    */

    'base_uri' => env('TELEPATH_BASE_URL', 'https://api.telegram.org'),
    'store' => env('TELEPATH_CACHE_STORE', 'file'),
    'log_api_calls' => (bool) env('TELEPATH_LOG_API_CALLS', false),
    'http' => [
        'timeout' => (int) env('TELEPATH_HTTP_TIMEOUT', 30),
        'download_timeout' => (int) env('TELEPATH_HTTP_DOWNLOAD_TIMEOUT', 120),
        'connect_timeout' => (int) env('TELEPATH_HTTP_CONNECT_TIMEOUT', 5),
    ],
    'conversation' => [
        'ttl' => (int) env('TELEPATH_CONVERSATION_TIMEOUT', 60),
    ],

    /*
     * Routes path
     */
    'routes' => base_path(env('TELEPATH_ROUTES', 'routes/telegram.php')),

    'profile' => 'default',

    /**
     * Flag to enable SpiritBoxAsync
     *
     * Require active queue:work process
     */
    'async' => env('TELEPATH_ASYNC', false),
    'async_queue' => env('TELEPATH_ASYNC_QUEUE'),
    'async_timeout' => (int) env('TELEPATH_ASYNC_TIMEOUT', 30),
    'async_tries' => (int) env('TELEPATH_ASYNC_TRIES', 3),
    'async_backoff' => (int) env('TELEPATH_ASYNC_BACKOFF', 5),
    // Never treat an empty secret as a valid webhook secret.
    'hook' => ['secret' => env('TELEPATH_WEBHOOK_SECRET') ?: null],

    /**
     * see @link \Lowel\Telepath\Config\Profile
     */
    'profiles' => [
        'default' => [
            'token' => env('TELEPATH_TOKEN'),
            'username' => env('TELEPATH_USERNAME', ''),
            'offset' => (int) env('TELEPATH_OFFSET', 0),
            'limit' => (int) env('TELEPATH_LIMIT', 100),
            'timeout' => (int) env('TELEPATH_TIMEOUT', 5),
            'allowed_updates' => env('TELEPATH_ALLOWED_UPDATES', '*'),

            'parse_mode' => ParseModeEnum::HTML->value,

            // todo: currently works only in webhook
            // BE CAREFUL: enabling this option may lead to lost updates if your bot cannot process them in time
            'repeat_after_exception' => (int) env('TELEPATH_REPEAT_AFTER_EXCEPTION', 1),
            'timeout_after_exception' => (int) env('TELEPATH_TIMEOUT_AFTER_EXCEPTION', 5),

            'whitelist' => env('TELEPATH_ADMINS', ''),
            'blacklist' => env('TELEPATH_BANNED', ''),

            // will send report about unhandled exceptions to the given chat_id instance (chat or dm)
            'chat_id_fallback' => env('TELEPATH_CHAT_ID_FALLBACK') ? (int) env('TELEPATH_CHAT_ID_FALLBACK') : null,
        ],
    ],
];
