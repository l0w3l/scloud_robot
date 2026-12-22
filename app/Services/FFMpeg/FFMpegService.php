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

    public function getFragmentPath(string $originalTrackUrl, string $streamUrl, int $duration = 30, ?string $coverPath = null): string
    {
        $path = self::fragmentPath($originalTrackUrl, $duration);
        if (is_file($path) && filesize($path) > 0) {
            return $path;
        }

        return Cache::lock('preview:'.md5($path), 40)->block(25, function () use ($path, $streamUrl, $duration, $coverPath) {
            clearstatcache(true, $path);
            if (is_file($path) && filesize($path) > 0) {
                return $path;
            }
            File::ensureDirectoryExists(dirname($path));
            $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
            try {
                $command = [
                    'ffmpeg', '-nostdin', '-v', 'error', '-y',
                    '-rw_timeout', '10000000', '-i', $streamUrl,
                ];
                if ($coverPath !== null && is_file($coverPath)) {
                    $command = [
                        ...$command,
                        '-i', $coverPath,
                        '-t', (string) $duration,
                        '-map', '0:a:0', '-map', '1:v:0',
                        '-acodec', 'libmp3lame', '-b:a', '96k',
                        '-c:v', 'copy',
                        '-id3v2_version', '3',
                        '-metadata:s:v', 'title=Album cover',
                        '-metadata:s:v', 'comment=Cover (front)',
                        '-disposition:v', 'attached_pic',
                        '-map_metadata', '-1', '-f', 'mp3', $temporary,
                    ];
                } else {
                    $command = [
                        ...$command,
                        '-t', (string) $duration, '-vn', '-acodec', 'libmp3lame',
                        '-b:a', '96k', '-map_metadata', '-1', '-f', 'mp3', $temporary,
                    ];
                }
                Process::timeout(20)->run($command)->throw();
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
