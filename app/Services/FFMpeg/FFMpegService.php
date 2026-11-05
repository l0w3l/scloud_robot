<?php

declare(strict_types=1);

namespace App\Services\FFMpeg;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Lowel\LaravelServiceMaker\Services\AbstractService;

class FFMpegService extends AbstractService implements FFMpegServiceInterface
{
    public static function fragmentPath(string $url, int $duration = 30): string
    {
        return storage_path('app/tmp/'.md5($url.$duration).'.mp3');
    }

    public function getFragmentPath(string $originalTrackUrl, string $streamUrl, int $duration = 30): string
    {
        $path = self::fragmentPath($originalTrackUrl, $duration);
        if (is_file($path) && filesize($path) > 0) {
            return $path;
        }

        return Cache::lock('preview:'.md5($path), 40)->block(25, function () use ($path, $streamUrl, $duration) {
            clearstatcache(true, $path);
            if (is_file($path) && filesize($path) > 0) {
                return $path;
            }
            File::ensureDirectoryExists(dirname($path));
            $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
            try {
                Process::timeout(20)->run([
                    'ffmpeg', '-nostdin', '-v', 'error', '-y',
                    '-rw_timeout', '10000000', '-i', $streamUrl,
                    '-t', (string) $duration, '-vn', '-acodec', 'libmp3lame',
                    '-b:a', '96k', '-map_metadata', '-1', '-f', 'mp3', $temporary,
                ])->throw();
                if (! is_file($temporary) || filesize($temporary) === 0) {
                    throw new \RuntimeException('FFmpeg produced an empty preview');
                }
                if (! rename($temporary, $path)) {
                    throw new \RuntimeException('Could not publish preview');
                }

                return $path;
            } finally {
                File::delete($temporary);
            }
        });
    }
}
