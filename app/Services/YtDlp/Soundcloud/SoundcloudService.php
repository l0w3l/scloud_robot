<?php

declare(strict_types=1);

namespace App\Services\YtDlp\Soundcloud;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Exceptions\Services\Soundcloud\BadFormatsException;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Services\YtDlp\Utils\Feeder;
use App\Services\YtDlp\Utils\OutputParser;
use App\Services\YtDlp\YtDlpClient;
use App\Services\YtDlp\YtDlpServiceInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lowel\LaravelServiceMaker\Services\AbstractService;
use RuntimeException;

/**
 * @implements YtDlpServiceInterface<SoundcloudTrackInfoData>
 */
class SoundcloudService extends AbstractService implements YtDlpServiceInterface
{
    public function __construct() {}

    public function getInfo(string $url)
    {
        $this->assertTrackUrl($url);
        $processResult = app(YtDlpClient::class)->run(
            ['--no-playlist', '-J', '--', $url],
            timeout: (int) config('ytdlp.metadata_timeout', 90),
            inlineAware: true,
        );

        if ($processResult->failed()) {
            if (str_contains(strtolower($processResult->errorOutput()), 'drm protected')) {
                throw new ProtectedMediaException($processResult->errorOutput());
            }
            throw new BadFormatsException($processResult->errorOutput());
        }

        return SoundcloudTrackInfoData::from($processResult->output());
    }

    public function download(string $url, ?callable $callback = null, ?string $format = null): string
    {
        $this->assertTrackUrl($url);
        $parser = new OutputParser;
        $feeder = new Feeder($parser);

        $arguments = [
            '--newline',
            '--progress-template',
            // "download:" — это scope, DLJSON — маркер, дальше валидный JSON
            'download:DLJSON:{"status":"%(progress.status)s","percent":"%(progress._percent_str)s","downloaded":"%(progress.downloaded_bytes)s","total":"%(progress.total_bytes)s","total_est":"%(progress.total_bytes_estimate)s","speed":"%(progress.speed)s","eta":"%(progress.eta)s","elapsed":"%(progress.elapsed)s"}',
            '--no-playlist',
            '--max-filesize',
            (string) config('ytdlp.max_bytes'),
            '-x',
            '--audio-format',
            'mp3',
            '--audio-quality',
            '0',
            '--add-metadata',
            '-o',
            '%(id)s/%(uploader)s - %(title)s.%(ext)s',
            '-P',
            Storage::disk('public')->path('soundcloud'),
            '--',
            $url,
        ];

        $outputPath = null;

        $result = app(YtDlpClient::class)->stream(
            $arguments,
            function (string $type, string $output) use ($feeder, $callback, &$outputPath): void {
                foreach ($feeder->feed($output, $type) as $event) {
                    if ($event->service === 'Metadata') {
                        $outputPath = Str::of($event->message)->match('/"(.+)"/')->value();
                    }

                    if ($callback !== null) {
                        $callback($event);
                    }
                }
            },
            timeout: (int) config('ytdlp.download_timeout', 600),
        );

        if ($result->failed() && str_contains(strtolower($result->errorOutput()), 'drm protected')) {
            throw new ProtectedMediaException($result->errorOutput());
        }
        $result->throw();

        if ($outputPath === null) {
            throw new RuntimeException("Failed save file (output path is null). Reason: {$url}");
        }
        if (! is_file($outputPath) || filesize($outputPath) === 0) {
            throw new RuntimeException("Downloaded SoundCloud file is missing or empty. Reason: {$url}");
        }
        if (filesize($outputPath) > (int) config('ytdlp.max_bytes', 50_000_000)) {
            throw new TooLargeFileForDownloadException;
        }

        return $outputPath;
    }

    public function search(string $searchText, int $offset, int $limit = 20): array
    {
        $limit = $offset + $limit;

        $arguments = [
            '-J',
            '--match-filter',
            'duration > 31 & availability != premium_only',
            '--playlist-start',
            (string) ($offset + 1),
            '--flat-playlist',
            "scsearch{$limit}:{$searchText}",
        ];

        $processResult = app(YtDlpClient::class)->run(
            $arguments,
            timeout: (int) config('ytdlp.metadata_timeout', 90),
            inlineAware: true,
        );

        if ($processResult->failed()) {
            if (str_contains(strtolower($processResult->errorOutput()), 'drm protected')) {
                throw new ProtectedMediaException($processResult->errorOutput());
            }
            throw new BadFormatsException($processResult->errorOutput());
        }

        $metadataCollection = [];

        foreach (json_decode($processResult->output(), true)['entries'] as $metadata) {
            $metadataCollection[] = SoundcloudTrackInfoData::from($metadata);
        }

        return $metadataCollection;
    }

    public function streamUrl(string $trackUrl): string
    {
        $this->assertTrackUrl($trackUrl);

        return Cache::remember('stream:'.md5($trackUrl), 3600, function () use ($trackUrl) {
            $result = app(YtDlpClient::class)->run(
                ['-g', '--', $trackUrl],
                timeout: 20,
            );

            if (! $result->successful()) {
                throw new RuntimeException($result->errorOutput());
            }

            return trim($result->output());
        });
    }

    private function assertTrackUrl(string $url): void
    {
        if (! preg_match('~^https://soundcloud\.com/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+(?:[?#].*)?$~D', $url)) {
            throw new BadFormatsException('Invalid SoundCloud track URL');
        }
    }
}
