<?php

return [
    'binary' => env('YTDLP_BINARY', 'yt-dlp'),
    'auto_update' => env('YTDLP_AUTO_UPDATE', true),
    'max_bytes' => 50_000_000,
];
