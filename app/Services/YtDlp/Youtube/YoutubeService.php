<?php

declare(strict_types=1);

namespace App\Services\YtDlp\Youtube;

use App\Data\YtDlp\Youtube\YoutubeVideoData;
use App\Exceptions\Services\Soundcloud\BadFormatsException;
use App\Services\Telegram\Inline\InlineSourceProcess;
use App\Services\YtDlp\Utils\Feeder;
use App\Services\YtDlp\Utils\OutputParser;
use App\Services\YtDlp\YtDlpBinary;
use App\Services\YtDlp\YtDlpServiceInterface;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Lowel\LaravelServiceMaker\Services\AbstractService;
use RuntimeException;

/**
 * @implements YtDlpServiceInterface<YoutubeVideoData>
 */
class YoutubeService extends AbstractService implements YtDlpServiceInterface
{
    public function __construct() {}

    public function getInfo(string $url)
    {
        $processResult = app(InlineSourceProcess::class)->run([YtDlpBinary::path(), '--cache-dir', storage_path('app/yt-dlp-cache'), '--no-playlist', '-J', '--', $url]);

        if ($processResult->failed()) {
            throw new BadFormatsException($processResult->errorOutput());
        }

        return YoutubeVideoData::from($processResult->output());
    }

    public function download(string $url, ?callable $callback = null, ?string $format = null): string
    {
        $parser = new OutputParser;
        $feeder = new Feeder($parser);

        if ($format === null) {
            throw new RuntimeException('YouTube video format required!');
        }

        $cmd = [
            YtDlpBinary::path(), '--cache-dir', storage_path('app/yt-dlp-cache'),
            '--newline',
            '--progress-template',
            // "download:" — это scope, DLJSON — маркер, дальше валидный JSON
            'download:DLJSON:{"status":"%(progress.status)s","percent":"%(progress._percent_str)s","downloaded":"%(progress.downloaded_bytes)s","total":"%(progress.total_bytes)s","total_est":"%(progress.total_bytes_estimate)s","speed":"%(progress.speed)s","eta":"%(progress.eta)s","elapsed":"%(progress.elapsed)s"}',
            '-f',
            $format,
            '--merge-output-format',
            'mp4',
            '-o',
            '%(id)s/'.$format.'/file.%(ext)s',
            '-P',
            Storage::disk('public')->path('youtube'),
            $url,
        ];

        $result = Process::timeout(600)->start($cmd)
            ->wait(function (string $type, string $output) use ($feeder, $callback): void {
                foreach ($feeder->feed($output, $type) as $event) {
                    logger('yt-dlp event', $event->toArray());

                    if ($callback !== null) {
                        $callback($event);
                    }
                }
            });

        $result->throw();

        return '';
    }

    public function search(string $searchText, int $offset, int $limit = 20): array
    {
        throw new RuntimeException('Search are not supported now');
    }

    public function streamUrl(string $trackUrl): string
    {
        throw new RuntimeException('Streams are not supported now');
    }
}
