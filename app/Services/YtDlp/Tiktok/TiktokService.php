<?php

namespace App\Services\YtDlp\Tiktok;

use App\Exceptions\TooLargeFileForDownloadException;
use App\Services\YtDlp\YtDlpClient;

class TiktokService
{
    public function resolveLink(string $text): ?string
    {
        if (! preg_match('~https?://(?:www\.|m\.|vm\.|vt\.)?tiktok\.com/[^\s<>]+~i', $text, $match)) {
            return null;
        }

        return rtrim($match[0], '.,)');
    }

    public function download(string $url, string $directory): string
    {
        if ($this->resolveLink($url) !== $url) {
            throw new \InvalidArgumentException('Invalid TikTok URL');
        }

        app(YtDlpClient::class)->run([
            '--no-playlist',
            '--max-filesize', (string) config('ytdlp.max_bytes'),
            '-f', 'b[ext=mp4]/b', '--remux-video', 'mp4',
            '-o', $directory.'/video.%(ext)s', '--', $url,
        ], timeout: (int) config('ytdlp.download_timeout', 600))->throw();

        $path = $directory.'/video.mp4';
        if (! is_file($path)) {
            throw new \RuntimeException('TikTok video was not downloaded (possibly exceeds size limit).');
        }
        if (filesize($path) > config('ytdlp.max_bytes')) {
            throw new TooLargeFileForDownloadException;
        }

        return $path;
    }
}
