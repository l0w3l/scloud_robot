<?php

declare(strict_types=1);

namespace App\Services\YtDlp\Generic;

use App\Data\YtDlp\EventData;
use App\Data\YtDlp\Generic\DownloadedMediaData;
use App\Data\YtDlp\Generic\GenericFormatData;
use App\Data\YtDlp\Generic\GenericMediaData;
use App\Exceptions\Services\Media\UnsupportedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\GenericMedia;
use App\Models\GenericMediaFormat;
use App\Services\Media\MediaUrlValidator;
use App\Services\YtDlp\Utils\Feeder;
use App\Services\YtDlp\Utils\OutputParser;
use App\Services\YtDlp\YtDlpClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class GenericMediaService
{
    private const PROGRESS_TEMPLATE = 'download:DLJSON:{"status":"%(progress.status)s","percent":"%(progress._percent_str)s","downloaded":"%(progress.downloaded_bytes)s","total":"%(progress.total_bytes)s","total_est":"%(progress.total_bytes_estimate)s","speed":"%(progress.speed)s","eta":"%(progress.eta)s","elapsed":"%(progress.elapsed)s"}';

    public function __construct(
        private readonly YtDlpClient $client,
        private readonly MediaUrlValidator $validator,
    ) {}

    public function extract(string $url): GenericMediaData
    {
        $this->validator->assertSafe($url);
        $cacheKey = 'generic:meta:'.hash('sha256', $url);
        $cached = Cache::get($cacheKey);
        if ($cached instanceof GenericMediaData) {
            return $cached;
        }

        $result = $this->client->run(
            ['-J', '--skip-download', '--no-playlist', '--', $url],
            timeout: (int) config('ytdlp.metadata_timeout', 90),
        );
        if ($result->failed()) {
            throw new UnsupportedMediaException($this->friendlyError($result->errorOutput()));
        }

        $info = json_decode($result->output(), true);
        if (! is_array($info)) {
            throw new UnsupportedMediaException('The source returned invalid metadata.');
        }

        if (isset($info['entries']) && is_array($info['entries'])) {
            $entries = array_values(array_filter($info['entries'], 'is_array'));
            $entry = collect($entries)->first(fn (array $item): bool => ! empty($item['formats']) || ! empty($item['url']));
            if ($entry === null) {
                throw new UnsupportedMediaException('The link does not contain downloadable media.');
            }
            $parentTitle = $info['title'] ?? null;
            $info = array_merge($info, $entry);
            if (! empty($parentTitle) && (empty($info['title']) || str_starts_with((string) $info['title'], 'Video '))) {
                $info['title'] = $parentTitle;
            }
        }

        $data = $this->parseInfo($info, $url);
        Cache::put($cacheKey, $data, now()->addMinutes(5));

        return $data;
    }

    public function chooseFormat(GenericMediaData $media, string $mode): GenericFormatData
    {
        if ($mode === 'audio') {
            foreach ($media->formats as $format) {
                if ($format->kind === 'audio') {
                    return $format;
                }
            }

            return new GenericFormatData('audio', 'Аудио (MP3)', 'bestaudio/best', null, null, null, 'mp3');
        }

        foreach ($media->formats as $format) {
            if ($format->kind === 'video') {
                return $format;
            }
        }
        foreach ($media->formats as $format) {
            if ($format->kind === 'image') {
                return $format;
            }
        }
        foreach ($media->formats as $format) {
            if ($format->kind === 'audio') {
                return $format;
            }
        }

        throw new UnsupportedMediaException('No downloadable formats found.');
    }

    public function persist(GenericMediaData $data): GenericMedia
    {
        $urlHash = hash('sha256', $data->sourceUrl);
        $now = now();

        $media = DB::transaction(function () use ($data, $urlHash, $now): GenericMedia {
            GenericMedia::query()->upsert(
                [[
                    'url_hash' => $urlHash,
                    'source_url' => $data->sourceUrl,
                    'webpage_url' => $data->webpageUrl,
                    'extractor' => $data->extractor,
                    'media_id' => $data->mediaId,
                    'title' => $data->title,
                    'uploader' => $data->uploader,
                    'duration' => $data->duration,
                    'thumbnail' => $data->thumbnail,
                    'is_live' => $data->isLive,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                ['url_hash'],
                ['source_url', 'webpage_url', 'extractor', 'media_id', 'title', 'uploader', 'duration', 'thumbnail', 'is_live', 'updated_at']
            );

            /** @var GenericMedia $media */
            $media = GenericMedia::query()->where('url_hash', $urlHash)->firstOrFail();

            $rows = [];
            foreach ($data->formats as $format) {
                $rows[] = [
                    'generic_media_id' => $media->id,
                    'kind' => $format->kind,
                    'label' => $format->label,
                    'selector' => $format->selector,
                    'format_key' => $format->key(),
                    'filesize' => $format->filesize,
                    'width' => $format->width,
                    'height' => $format->height,
                    'ext' => $format->ext,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($rows !== []) {
                GenericMediaFormat::query()->upsert(
                    $rows,
                    ['generic_media_id', 'format_key'],
                    ['kind', 'label', 'selector', 'filesize', 'width', 'height', 'ext', 'updated_at']
                );
            }

            return $media;
        });

        return $media->refresh()->load('formats');
    }

    public function formatModel(GenericMedia $media, GenericFormatData $format): GenericMediaFormat
    {
        return GenericMediaFormat::query()->firstOrCreate(
            ['generic_media_id' => $media->id, 'format_key' => $format->key()],
            [
                'kind' => $format->kind,
                'label' => $format->label,
                'selector' => $format->selector,
                'filesize' => $format->filesize,
                'width' => $format->width,
                'height' => $format->height,
                'ext' => $format->ext,
            ]
        );
    }

    public function cachedFormat(string $url, string $mode): ?GenericMediaFormat
    {
        $media = GenericMedia::query()->where('url_hash', hash('sha256', $url))->first();
        if ($media === null) {
            return null;
        }

        $query = $media->formats()->whereNotNull('file_id');
        if ($mode === 'audio') {
            /** @var GenericMediaFormat|null $format */
            $format = $query->where('kind', 'audio')->first();

            return $format;
        }

        /** @var GenericMediaFormat|null $format */
        $format = $query->whereIn('kind', ['video', 'image'])->orderByDesc('height')->first();
        if ($format !== null) {
            return $format;
        }

        /** @var GenericMediaFormat|null $fallback */
        $fallback = $media->formats()->whereNotNull('file_id')->where('kind', 'audio')->first();

        return $fallback;
    }

    /**
     * @param  callable(EventData): void|null  $onEvent
     */
    public function download(GenericMediaData|GenericMedia $media, GenericFormatData $format, string $directory, ?callable $onEvent = null): DownloadedMediaData
    {
        File::ensureDirectoryExists($directory);
        $maxBytes = (int) config('ytdlp.max_bytes', 50_000_000);
        $parser = new OutputParser;
        $feeder = new Feeder($parser);
        $selector = $format->selector !== '' ? $format->selector : 'best';
        $sourceUrl = $media instanceof GenericMedia ? $media->source_url : $media->sourceUrl;

        $arguments = [
            '--newline',
            '--progress-template',
            self::PROGRESS_TEMPLATE,
            '--no-playlist',
            '--max-filesize', (string) $maxBytes,
            '-P', $directory,
            '-o', 'media.%(ext)s',
            '-f', $selector,
        ];

        if ($format->kind === 'audio') {
            $arguments = array_merge($arguments, [
                '-x', '--audio-format', 'mp3', '--audio-quality', '0', '--add-metadata',
            ]);
        } elseif ($format->kind === 'video') {
            $arguments = array_merge($arguments, [
                '--merge-output-format', 'mp4',
            ]);
        }

        $arguments[] = '--';
        $arguments[] = $sourceUrl;

        $result = $this->client->stream(
            $arguments,
            function (string $type, string $output) use ($feeder, $onEvent): void {
                foreach ($feeder->feed($output, $type) as $event) {
                    if ($onEvent !== null) {
                        $onEvent($event);
                    }
                }
            },
            timeout: (int) config('ytdlp.download_timeout', 600),
        );
        $result->throw();

        $path = $this->findDownloadedFile($directory);
        if ($path === null) {
            throw new \RuntimeException('The source did not produce a media file.');
        }
        $size = filesize($path);
        if ($size === false || $size === 0) {
            throw new \RuntimeException('The downloaded file is empty.');
        }
        if ($size > $maxBytes) {
            throw new TooLargeFileForDownloadException('Media exceeds the configured size limit.');
        }

        return new DownloadedMediaData(
            path: $path,
            kind: $format->kind,
            ext: strtolower(pathinfo($path, PATHINFO_EXTENSION)),
            filesize: $size,
        );
    }

    public function caption(GenericMedia $media, ?string $username = null): string
    {
        $title = Str::limit($media->title ?: 'Media', 120);
        $lines = ['<b>'.e($title).'</b>'];
        if ($media->uploader) {
            $lines[] = e(Str::limit($media->uploader, 40));
        }
        if ($username) {
            $lines[] = '@'.e(Str::limit($username, 40));
        }

        return implode("\n", $lines);
    }

    private function parseInfo(array $info, string $sourceUrl): GenericMediaData
    {
        $maxBytes = (int) config('ytdlp.max_bytes', 50_000_000);
        $title = trim((string) ($info['title'] ?? $info['fulltitle'] ?? 'Media'));
        $uploader = $info['uploader'] ?? $info['channel'] ?? $info['creator'] ?? null;
        $uploader = is_string($uploader) && trim($uploader) !== '' ? trim($uploader) : null;
        $thumbnail = $info['thumbnail'] ?? null;
        if (! is_string($thumbnail) || $thumbnail === '') {
            $thumbnails = is_array($info['thumbnails'] ?? null) ? $info['thumbnails'] : [];
            $lastThumbnail = collect($thumbnails)->filter(fn ($item) => is_array($item) && is_string($item['url'] ?? null))->last();
            $thumbnail = is_array($lastThumbnail) ? (string) $lastThumbnail['url'] : null;
        }
        $duration = $info['duration'] ?? null;
        $duration = is_numeric($duration) ? max(0, (int) $duration) : null;
        $liveStatus = (string) ($info['live_status'] ?? '');
        $isLive = ($info['is_live'] ?? false) === true || in_array($liveStatus, ['is_live', 'is_upcoming'], true);

        if ($isLive) {
            throw new UnsupportedMediaException('Live streams are not supported.');
        }

        $formats = $this->buildFormats($info, $maxBytes);
        if ($formats === []) {
            if (! empty($info['formats']) || ! empty($info['url'])) {
                throw new TooLargeFileForDownloadException('All available formats exceed the size limit.');
            }
            throw new UnsupportedMediaException('No downloadable formats found for this link.');
        }

        return new GenericMediaData(
            sourceUrl: $sourceUrl,
            webpageUrl: is_string($info['webpage_url'] ?? null) && $info['webpage_url'] !== '' ? $info['webpage_url'] : $sourceUrl,
            extractor: (string) ($info['extractor_key'] ?? $info['extractor'] ?? 'generic'),
            mediaId: (string) ($info['id'] ?? ''),
            title: $title !== '' ? $title : 'Media',
            uploader: $uploader,
            duration: $duration,
            thumbnail: $thumbnail,
            isLive: $isLive,
            formats: $formats,
        );
    }

    /**
     * @return GenericFormatData[]
     */
    private function buildFormats(array $info, int $maxBytes): array
    {
        $rawFormats = is_array($info['formats'] ?? null) ? $info['formats'] : [];
        if ($rawFormats === [] && ! empty($info['url'])) {
            $rawFormats = [[
                'format_id' => 'best',
                'url' => $info['url'],
                'ext' => $info['ext'] ?? null,
                'vcodec' => $info['vcodec'] ?? null,
                'acodec' => $info['acodec'] ?? null,
                'width' => $info['width'] ?? null,
                'height' => $info['height'] ?? null,
                'filesize' => $info['filesize'] ?? null,
            ]];
        }

        $videoFormats = [];
        $audioFormats = [];
        $imageFormats = [];

        foreach ($rawFormats as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $formatId = $raw['format_id'] ?? null;
            if (! is_string($formatId) || $formatId === '') {
                continue;
            }
            $ext = strtolower((string) ($raw['ext'] ?? $raw['video_ext'] ?? ''));
            $protocol = strtolower((string) ($raw['protocol'] ?? ''));
            $note = strtolower((string) ($raw['format_note'] ?? ''));
            if (str_contains($note, 'storyboard') || str_starts_with($formatId, 'sb') || $protocol === 'mhtml' || $ext === 'mhtml') {
                continue;
            }

            $vcodec = isset($raw['vcodec']) && is_string($raw['vcodec']) ? $raw['vcodec'] : null;
            $acodec = isset($raw['acodec']) && is_string($raw['acodec']) ? $raw['acodec'] : null;
            $width = isset($raw['width']) && is_numeric($raw['width']) ? (int) $raw['width'] : null;
            $height = isset($raw['height']) && is_numeric($raw['height']) ? (int) $raw['height'] : null;
            $filesize = $raw['filesize'] ?? $raw['filesize_approx'] ?? null;
            $filesize = is_numeric($filesize) ? max(0, (int) $filesize) : null;

            $isImageExt = in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'bmp', 'avif'], true);
            $hasVideo = $vcodec !== null && $vcodec !== 'none';
            $hasAudio = $acodec !== null && $acodec !== 'none';
            $videoExt = in_array($ext, ['mp4', 'webm', 'mkv', 'mov', 'flv', '3gp', 'ts', 'm4v'], true);

            $format = [
                'format_id' => $formatId,
                'ext' => $ext !== '' ? $ext : null,
                'vcodec' => $vcodec,
                'acodec' => $acodec,
                'width' => $width,
                'height' => $height,
                'filesize' => $filesize,
            ];

            if ($isImageExt && ! $hasVideo && ! $hasAudio) {
                $imageFormats[] = $format;
            } elseif ($hasVideo) {
                $videoFormats[] = $format;
            } elseif ($hasAudio) {
                $audioFormats[] = $format;
            } elseif ($videoExt || ($height !== null && $height > 0)) {
                $videoFormats[] = $format;
            } else {
                $audioFormats[] = $format;
            }
        }

        $bestAudio = collect($audioFormats)
            ->filter(fn (array $format): bool => $format['filesize'] === null || $format['filesize'] <= $maxBytes)
            ->sortByDesc(fn (array $format): int => $format['filesize'] ?? 0)
            ->first();
        $audioSelector = is_array($bestAudio) ? $bestAudio['format_id'] : null;
        $audioSize = is_array($bestAudio) ? $bestAudio['filesize'] : null;

        $byHeight = [];
        foreach ($videoFormats as $video) {
            $selector = $video['format_id'];
            $size = $video['filesize'];
            $acodec = $video['acodec'];
            $hasAudio = $acodec !== null && $acodec !== '' && $acodec !== 'none';
            if (! $hasAudio && $audioSelector !== null) {
                $selector .= '+'.$audioSelector;
                $size = $size !== null && $audioSize !== null ? $size + $audioSize : null;
            }
            if ($size !== null && $size > $maxBytes) {
                continue;
            }
            $height = $video['height'];
            $key = $height !== null && $height > 0 ? (string) $height : 'w'.($video['width'] ?? '?');
            $candidate = new GenericFormatData(
                kind: 'video',
                label: '',
                selector: $selector,
                filesize: $size,
                width: $video['width'],
                height: $height,
                ext: $video['ext'],
            );
            $score = ($candidate->filesize ?? 0) * 1000 + ($candidate->height ?? 0);
            if (! isset($byHeight[$key]) || $score > $byHeight[$key][1]) {
                $byHeight[$key] = [$candidate, $score];
            }
        }

        $options = collect($byHeight)
            ->map(fn (array $pair): GenericFormatData => $pair[0])
            ->sortByDesc(fn (GenericFormatData $format): array => [$format->height ?? 0, $format->filesize ?? 0])
            ->take(5)
            ->map(fn (GenericFormatData $format): GenericFormatData => new GenericFormatData(
                kind: 'video',
                label: $this->videoLabel($format),
                selector: $format->selector,
                filesize: $format->filesize,
                width: $format->width,
                height: $format->height,
                ext: $format->ext,
            ))
            ->values()
            ->all();

        if ($options === [] && $videoFormats !== []) {
            $best = collect($videoFormats)
                ->filter(fn (array $format): bool => $format['filesize'] === null || $format['filesize'] <= $maxBytes)
                ->sortByDesc(fn (array $format): array => [$format['height'] ?? 0, $format['filesize'] ?? 0])
                ->first();
            if (is_array($best)) {
                $selector = $best['format_id'];
                $bestHasAudio = $best['acodec'] !== null && $best['acodec'] !== '' && $best['acodec'] !== 'none';
                if (! $bestHasAudio && $audioSelector !== null) {
                    $selector .= '+'.$audioSelector;
                }
                $options[] = new GenericFormatData('video', 'Видео', $selector, $best['filesize'], $best['width'], $best['height'], $best['ext']);
            }
        }

        $canOfferAudio = $audioFormats === [] ? $videoFormats !== [] : $audioSelector !== null;
        if ($canOfferAudio && ($videoFormats !== [] || $audioFormats !== [])) {
            $options[] = new GenericFormatData('audio', 'Аудио (MP3)', 'bestaudio/best', $audioSize, null, null, 'mp3');
        }

        if ($options === [] && $imageFormats !== []) {
            $bestImage = collect($imageFormats)
                ->filter(fn (array $format): bool => $format['filesize'] === null || $format['filesize'] <= $maxBytes)
                ->sortByDesc(fn (array $format): int => (int) ($format['width'] ?? 0) * (int) ($format['height'] ?? 0))
                ->first();
            if (is_array($bestImage)) {
                $options[] = new GenericFormatData(
                    'image',
                    'Фото'.($bestImage['ext'] ? ' ('.$bestImage['ext'].')' : ''),
                    $bestImage['format_id'],
                    $bestImage['filesize'],
                    $bestImage['width'],
                    $bestImage['height'],
                    $bestImage['ext'],
                );
            }
        }

        return $options;
    }

    private function videoLabel(GenericFormatData $format): string
    {
        $label = $format->height
            ? $format->height.'p'
            : ($format->ext ? strtoupper($format->ext) : 'Видео');
        if ($format->filesize !== null) {
            $label .= ' (~'.$this->humanFileSize($format->filesize).')';
        }

        return $label;
    }

    private function humanFileSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $pow = $bytes > 0 ? min((int) floor(log($bytes, 1024)), count($units) - 1) : 0;
        $value = $bytes / (1024 ** $pow);

        return round($value, 1).' '.$units[$pow];
    }

    private function findDownloadedFile(string $directory): ?string
    {
        $files = collect(File::files($directory))->filter(function (\SplFileInfo $file): bool {
            $name = $file->getFilename();
            if (str_starts_with($name, '.')) {
                return false;
            }
            if (preg_match('/\.(part|ytdl|temp)$/i', $name) || str_contains($name, '.part-Frag')) {
                return false;
            }

            return $file->getSize() > 0;
        })->sortByDesc(fn (\SplFileInfo $file): int => $file->getSize());

        $file = $files->first();

        return $file instanceof \SplFileInfo ? $file->getPathname() : null;
    }

    private function friendlyError(string $error): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $error))));
        $last = $lines !== [] ? end($lines) : 'The source is unavailable or unsupported.';

        return Str::limit((string) $last, 300);
    }
}
