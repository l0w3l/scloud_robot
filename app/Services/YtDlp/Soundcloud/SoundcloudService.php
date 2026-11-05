<?php

declare(strict_types=1);

namespace App\Services\YtDlp\Soundcloud;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Exceptions\Services\Soundcloud\BadFormatsException;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Services\Telegram\Inline\InlineSourceProcess;
use App\Services\YtDlp\Utils\Feeder;
use App\Services\YtDlp\Utils\OutputParser;
use App\Services\YtDlp\YtDlpBinary;
use App\Services\YtDlp\YtDlpServiceInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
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
        $processResult = app(InlineSourceProcess::class)->run([YtDlpBinary::path(), '--cache-dir', storage_path('app/yt-dlp-cache'), '--no-playlist', '-J', '--', $url]);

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
        $parser = new OutputParser;
        $feeder = new Feeder($parser);

        $cmd = [
            YtDlpBinary::path(), '--cache-dir', storage_path('app/yt-dlp-cache'),
            '--newline',
            '--progress-template',
            // "download:" — это scope, DLJSON — маркер, дальше валидный JSON
            'download:DLJSON:{"status":"%(progress.status)s","percent":"%(progress._percent_str)s","downloaded":"%(progress.downloaded_bytes)s","total":"%(progress.total_bytes)s","total_est":"%(progress.total_bytes_estimate)s","speed":"%(progress.speed)s","eta":"%(progress.eta)s","elapsed":"%(progress.elapsed)s"}',
            '-x',
            '--audio-format',
            'mp3',
            '--add-metadata',
            '-o',
            '%(id)s/%(uploader)s - %(title)s.%(ext)s',
            '-P',
            Storage::disk('public')->path('soundcloud'),
            $url,
        ];

        $outputPath = null;

        $result = Process::timeout(600)->start($cmd)
            ->wait(function (string $type, string $output) use ($feeder, $callback, &$outputPath): void {

                foreach ($feeder->feed($output, $type) as $event) {

                    if ($event->service === 'Metadata') {
                        $outputPath = Str::of($event->message)->match('/"(.+)"/')->value();
                    }

                    logger('yt-dlp event', $event->toArray());

                    if ($callback !== null) {
                        $callback($event);
                    }
                }
            });

        if ($result->failed() && str_contains(strtolower($result->errorOutput()), 'drm protected')) {
            throw new ProtectedMediaException($result->errorOutput());
        }
        $result->throw();

        if ($outputPath === null) {
            throw new RuntimeException("Failed save file (output path is null). Reason: {$url}");
        }

        return $outputPath;
    }

    public function search(string $searchText, int $offset, int $limit = 20): array
    {
        $limit = $offset + $limit;

        $cmd = [
            YtDlpBinary::path(), '--cache-dir', storage_path('app/yt-dlp-cache'),
            '-J',
            '--match-filter',
            'duration > 31 & availability != premium_only',
            '--playlist-start',
            (string) ($offset + 1),
            '--flat-playlist',
            "scsearch{$limit}:{$searchText}",
        ];

        $processResult = app(InlineSourceProcess::class)->run($cmd);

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
        return Cache::remember('stream:'.md5($trackUrl), 3600, function () use ($trackUrl) {

            $result = Process::timeout(20)->run([
                YtDlpBinary::path(), '--cache-dir', storage_path('app/yt-dlp-cache'),
                '-g',
                $trackUrl,
            ]);

            if (! $result->successful()) {
                throw new RuntimeException($result->errorOutput());
            }

            return trim($result->output());
        });
    }
}
