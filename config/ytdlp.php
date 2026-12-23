<?php

$list = static function (?string $value, string $separator = '|'): array {
    if ($value === null || trim($value) === '') {
        return [];
    }

    return array_values(array_filter(
        array_map('trim', explode($separator, $value)),
        static fn (string $item): bool => $item !== ''
    ));
};

return [
    'binary' => env('YTDLP_BINARY', 'yt-dlp'),

    // Managed executable directory. Defaults to storage/app/bin outside Docker.
    'managed_dir' => env('YTDLP_MANAGED_DIR'),

    'auto_update' => filter_var(env('YTDLP_AUTO_UPDATE', true), FILTER_VALIDATE_BOOL),
    'update_cron' => env('YTDLP_UPDATE_CRON', '17 */6 * * *'),
    'update_repository' => env('YTDLP_UPDATE_REPOSITORY', 'yt-dlp/yt-dlp'),
    'github_token' => env('YTDLP_GITHUB_TOKEN', env('GITHUB_TOKEN')),
    'update_max_bytes' => (int) env('YTDLP_UPDATE_MAX_BYTES', 30_000_000),

    'max_bytes' => (int) env('YTDLP_MAX_BYTES', 50_000_000),
    'playlist_max_tracks' => max(1, (int) env('YTDLP_PLAYLIST_MAX_TRACKS', 50)),
    'profile_max_tracks' => max(1, (int) env('YTDLP_PROFILE_MAX_TRACKS', 100)),
    'metadata_timeout' => (int) env('YTDLP_METADATA_TIMEOUT', 90),
    'download_timeout' => (int) env('YTDLP_DOWNLOAD_TIMEOUT', 600),
    'temp_ttl_hours' => (int) env('YTDLP_TEMP_TTL_HOURS', 24),

    'cache_dir' => env('YTDLP_CACHE_DIR'),
    'cookies_file' => env('YTDLP_COOKIES_FILE'),
    'proxy' => env('YTDLP_PROXY'),
    'impersonate' => env('YTDLP_IMPERSONATE'),
    'generic_impersonate' => env('YTDLP_GENERIC_IMPERSONATE'),
    'js_runtimes' => env('YTDLP_JS_RUNTIMES'),
    // "none" disables fetching remote JS components (recommended when yt-dlp-ejs is installed).
    'remote_components' => env('YTDLP_REMOTE_COMPONENTS', 'none'),
    'xff' => env('YTDLP_XFF'),
    'ffmpeg_location' => env('YTDLP_FFMPEG_LOCATION'),
    // Optional bgutil PO token provider URL (e.g. http://ytdlp-pot:4416 in Docker Compose).
    'pot_provider_url' => env('YTDLP_POT_PROVIDER_URL'),

    'socket_timeout' => (int) env('YTDLP_SOCKET_TIMEOUT', 20),
    'retries' => (int) env('YTDLP_RETRIES', 5),
    'fragment_retries' => (int) env('YTDLP_FRAGMENT_RETRIES', 5),
    'extractor_retries' => (int) env('YTDLP_EXTRACTOR_RETRIES', 2),
    'file_access_retries' => (int) env('YTDLP_FILE_ACCESS_RETRIES', 3),
    'concurrent_fragments' => max(1, (int) env('YTDLP_CONCURRENT_FRAGMENTS', 4)),
    'retry_sleep' => $list(
        env('YTDLP_RETRY_SLEEP', 'http:exp=2:60|fragment:exp=1:15|extractor:exp=3:60')
    ),
    // Extra --extractor-args values, pipe-separated: "youtube:player_client=...|twitter:api=legacy".
    'extractor_args' => $list(env('YTDLP_EXTRACTOR_ARGS')),

    // Optional pacing for rate-limited hosts. Keep empty for fast inline requests.
    'sleep_requests' => env('YTDLP_SLEEP_REQUESTS'),
    'sleep_interval' => env('YTDLP_SLEEP_INTERVAL'),
    'max_sleep_interval' => env('YTDLP_MAX_SLEEP_INTERVAL'),
];
