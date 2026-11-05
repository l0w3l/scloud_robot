<?php

namespace App\Services\YtDlp;

class YtDlpBinary
{
    public static function path(): string
    {
        $managed = storage_path('app/bin/yt-dlp');

        return is_file($managed) ? $managed : config('ytdlp.binary', 'yt-dlp');
    }
}
