<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Data\YtDlp\Youtube\YoutubeVideoData;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\SoundcloudSearchTrack;
use App\Models\SoundcloudTrack;
use App\Models\YoutubeVideo;
use App\Services\Telegram\Inline\InlineRequestContext;
use App\Services\YtDlp\YtDlpServiceFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Lowel\LaravelServiceMaker\Services\AbstractService;
use Str;

class TelegramService extends AbstractService implements TelegramServiceInterface
{
    public function __construct(
        public YtDlpServiceFactory $ytDlpServiceFactory,
    ) {}

    public function resolveYoutubeLink(string $rawText): null|string|YoutubeVideo
    {
        // short link
        $videoId = Str::of($rawText)->match('/^(?:https?:\/\/)?(?:(?:www|m|music)\.)?(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})(?:[\/?#].*)?$/')->value();

        if (! empty($videoId)) {
            if ($existedVideo = YoutubeVideo::whereYoutubeId($videoId)->first()) {
                return $existedVideo;
            } else {
                return $videoId;
            }
        }

        return null;
    }

    public function collectYoutubeMetadata(string $videoUrl): ?YoutubeVideoData
    {
        $videoData = $this->ytDlpServiceFactory->youtube()->getInfo(preg_match('/^[A-Za-z0-9_-]{11}$/', $videoUrl) ? "https://youtu.be/{$videoUrl}" : $videoUrl);
        $maxBytes = max(1, (int) config('ytdlp.max_bytes', 50_000_000));

        $formats = $videoData->formats;
        $videoData->formats = [];

        foreach ($formats as $format) {
            $format->filesize ??= $format->filesize_approx;
            if ($format->resolution === null || $format->resolution === '') {
                $format->resolution = $format->width && $format->height
                    ? "{$format->width}x{$format->height}"
                    : ($format->height ? "{$format->height}p" : 'video');
            }
        }

        // sort by filesize
        usort($formats, function ($a, $b) {
            return ($a->filesize ?? PHP_INT_MAX) <=> ($b->filesize ?? PHP_INT_MAX);
        });

        $audioCandidate = null; // best audio candidate
        $resolutionMap = []; // collect same resolutions
        foreach ($formats as $format) {
            $sizeFits = $format->filesize === null || $format->filesize < $maxBytes;
            if (! $sizeFits) {
                continue;
            }
            if ($format->resolution === 'audio only') {
                if ($format->filesize !== null && $format->filesize > ($audioCandidate->filesize ?? 0)) {
                    $audioCandidate = $format;
                }
            } elseif (! isset($resolutionMap[$format->resolution])) {
                $videoData->formats[] = $format;
                $resolutionMap[$format->resolution] = true;
            }
        }

        // check sound compability
        if ($audioCandidate) {
            foreach ($videoData->formats as &$format) {
                $combinedSize = ($format->filesize !== null && $audioCandidate->filesize !== null)
                    ? $format->filesize + $audioCandidate->filesize
                    : null;
                if ($combinedSize !== null && $combinedSize > $maxBytes) {
                    $format->resolution = 'no audio '.$format->resolution;
                } else {
                    $format->filesize = $combinedSize;
                    $format->format_id .= '+'.$audioCandidate->format_id;
                }
            }

            $videoData->formats[] = $audioCandidate;
        } else {
            foreach ($videoData->formats as &$format) {
                $format->resolution = 'no audio '.$format->resolution;
            }
        }

        if (empty($videoData->formats)) {
            throw new TooLargeFileForDownloadException('File to large for download');
        }

        return $videoData;
    }

    public function resolveSoundcloudLink(string $rawText): null|string|SoundcloudTrack
    {
        // short link
        $shortUrl = Str::of($rawText)->match('/https:\/\/on\.soundcloud\.com\/[A-Za-z0-9_-]+/')->value();

        if (! empty($shortUrl)) {
            if ($existedTrack = SoundcloudTrack::whereShortUrl($shortUrl)->first()) {
                return $existedTrack;
            } else {
                try {
                    $response = Http::withOptions([
                        'allow_redirects' => false,
                    ])->connectTimeout(1)->timeout(app(InlineRequestContext::class)->sourceTimeout(10))->get($shortUrl);
                } catch (\Throwable $e) {
                    Log::debug('SoundCloud short link resolution failed', ['error' => $e->getMessage()]);

                    return null;
                }

                $directLink = (string) $response->header('Location');
                $trackUrl = Str::of($directLink)
                    ->match('/https:\/\/soundcloud\.com\/[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+(?=\/?(?:[?#\s]|$))/')
                    ->value();

                if ($trackUrl !== '' && ($existedTrack = SoundcloudTrack::wherePageUrl($trackUrl)->first())) {
                    $existedTrack->update(['short_url' => $shortUrl]);

                    return $existedTrack;
                }
            }
        } else {
            $trackUrl = Str::of($rawText)->match('/https:\/\/soundcloud\.com\/[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+(?=\/?(?:[?#\s]|$))/')->value();

            if ($trackUrl !== '' && ($existedTrack = SoundcloudTrack::wherePageUrl($trackUrl)->first())) {
                return $existedTrack;
            }
        }
        if (! empty($trackUrl)) {
            return $trackUrl;
        }

        return null;
    }

    /**
     * @throws TooLargeFileForDownloadException
     */
    /**
     * @throws ProtectedMediaException
     * @throws TooLargeFileForDownloadException
     */
    public function collectSoundcloudMetadata(string $trackUrl): SoundcloudTrackInfoData
    {
        $metadata = $this->ytDlpServiceFactory
            ->soundcloud()
            ->getInfo($trackUrl);

        $metadata->page_url = $trackUrl;

        $maxBytes = max(1, (int) config('ytdlp.max_bytes', 50_000_000));
        foreach ($metadata->formats?->toCollection() ?? collect() as $format) {
            if (($format->filesize_approx ?? 0) > $maxBytes) {
                throw new TooLargeFileForDownloadException;
            }
        }

        return $metadata;
    }

    /**
     * @throws ProtectedMediaException
     */
    public function downloadSoundcloudTrack(string $trackUrl, SoundcloudTrackInfoData $metadata, ?callable $eventHandler = null): SoundcloudTrack
    {
        $storagePath = $this->ytDlpServiceFactory
            ->soundcloud()
            ->download($trackUrl, $eventHandler);

        return SoundcloudTrack::createFrom($storagePath, $metadata);
    }

    public function smartSoundcloudSearch(string $rawText, int $offset, int $limit): array
    {
        /** @var SoundcloudTrackInfoData[] */
        $tracksFromSearch = Cache::remember('scsearch:'.hash('sha256', json_encode([$rawText, $offset, $limit])), 300, fn () => $this->ytDlpServiceFactory->soundcloud()->search($rawText, $offset, $limit));

        if ($tracksFromSearch === []) {
            return [];
        }
        SoundcloudSearchTrack::upsert(array_map(fn ($track) => [
            'soundcloud_id' => $track->soundcloud_id,
            'webpage_url' => $track->webpage_url,
        ], $tracksFromSearch), ['soundcloud_id'], ['webpage_url']);
        $cached = SoundcloudTrack::whereIn('soundcloud_id', array_map(fn ($track) => $track->soundcloud_id, $tracksFromSearch))
            ->whereNotNull('file_id')->with('thumbnails')->get()->keyBy('soundcloud_id');

        return array_map(fn ($track) => $cached->get($track->soundcloud_id) ?? $track, $tracksFromSearch);
    }
}
