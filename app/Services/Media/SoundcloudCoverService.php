<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class SoundcloudCoverService
{
    private const TELEGRAM_THUMBNAIL_SIZE = 320;

    private const MAX_TELEGRAM_THUMBNAIL_BYTES = 200_000;

    private const MAX_SOURCE_BYTES = 5_000_000;

    /**
     * Pick the largest usable SoundCloud artwork URL from metadata or DB thumbnails.
     *
     * @param  iterable<array<string, mixed>|object>  $thumbnails
     */
    public function bestUrl(iterable $thumbnails): ?string
    {
        $bestUrl = null;
        $bestScore = -1;

        foreach ($thumbnails as $thumbnail) {
            $url = is_array($thumbnail) ? ($thumbnail['url'] ?? null) : ($thumbnail->url ?? null);
            if (! is_string($url) || ! $this->isAllowedUrl($url)) {
                continue;
            }

            $width = is_array($thumbnail) ? ($thumbnail['width'] ?? null) : ($thumbnail->width ?? null);
            $width = is_numeric($width) ? (int) $width : 0;
            $score = $width;
            if (str_contains(strtolower($url), '-original.')) {
                $score += 1000;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestUrl = $url;
            }
        }

        return $bestUrl;
    }

    public function isAllowedUrl(string $url): bool
    {
        return preg_match('~^https://(?:[a-z0-9-]+\.)*sndcdn\.com/~i', $url) === 1;
    }

    /**
     * Download a cover and prepare a Telegram-compatible 320px JPEG thumbnail.
     * The caller must delete the returned temporary file.
     */
    public function prepare(?string $url): ?string
    {
        if ($url === null || ! $this->isAllowedUrl($url)) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Safari/537.36',
            ])->connectTimeout(2)->timeout(8)->get($url);
        } catch (\Throwable $e) {
            Log::debug('SoundCloud cover download failed', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();
        if ($body === '' || strlen($body) > self::MAX_SOURCE_BYTES) {
            return null;
        }

        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $extension = 'jpg';
        }

        $sourcePath = storage_path('app/tmp/cover-src-'.bin2hex(random_bytes(8)).'.'.$extension);
        $outputPath = storage_path('app/tmp/cover-'.bin2hex(random_bytes(8)).'.jpg');
        File::ensureDirectoryExists(dirname($sourcePath));
        $generated = false;

        try {
            file_put_contents($sourcePath, $body);

            foreach ([3, 6, 10] as $quality) {
                if (is_file($outputPath)) {
                    unlink($outputPath);
                }
                $result = Process::timeout(10)->run([
                    'ffmpeg', '-nostdin', '-v', 'error', '-y',
                    '-i', $sourcePath,
                    '-vf', "crop='min(iw,ih)':'min(iw,ih)':'max(0,(iw-min(iw,ih))/2)':'max(0,(ih-min(iw,ih))/2)',scale='min(".self::TELEGRAM_THUMBNAIL_SIZE.",iw)':'min(".self::TELEGRAM_THUMBNAIL_SIZE.",ih)'",
                    '-frames:v', '1', '-q:v', (string) $quality, $outputPath,
                ]);
                if ($result->failed()) {
                    Log::debug('SoundCloud cover conversion failed', [
                        'url' => $url,
                        'error' => $result->errorOutput(),
                    ]);

                    return null;
                }

                clearstatcache(true, $outputPath);
                if (is_file($outputPath) && filesize($outputPath) > 0 && filesize($outputPath) <= self::MAX_TELEGRAM_THUMBNAIL_BYTES) {
                    $generated = true;

                    return $outputPath;
                }
            }

            return null;
        } finally {
            if (is_file($sourcePath)) {
                unlink($sourcePath);
            }
            if (! $generated && is_file($outputPath)) {
                unlink($outputPath);
            }
        }
    }
}
