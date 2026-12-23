<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Data\YtDlp\Youtube\YoutubeVideoData;
use App\Data\YtDlp\Youtube\YoutubeVideoFormatData;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\SoundcloudSearchTrack;
use App\Models\SoundcloudTrack;
use App\Models\YoutubeVideo;
use App\Services\Telegram\Inline\InlineRequestContext;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use App\Services\YtDlp\YtDlpServiceFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Lowel\LaravelServiceMaker\Services\AbstractService;
use Str;

class TelegramService extends AbstractService implements TelegramServiceInterface
{
    private const AUDIO_ORIGINAL_PREFERENCE = 10;

    public function __construct(
        public YtDlpServiceFactory $ytDlpServiceFactory,
    ) {}

    public function resolveYoutubeLink(string $rawText): null|string|YoutubeVideo
    {
        // short link
        $videoId = Str::of($rawText)->match('/^(?:https?:\/\/)?(?:(?:www|m|music)\.)?(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})(?:[\/?#].*)?$/')->value();

        if (! empty($videoId)) {
            if ($existedVideo = YoutubeVideo::whereYoutubeId($videoId)->first()) {
                if ($existedVideo->metadata_version >= YoutubeVideo::METADATA_VERSION && $existedVideo->formats()->exists()) {
                    return $existedVideo;
                }

                return $videoId;
            }

            return $videoId;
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
                if ($this->isAudioOnly($format)) {
                    $format->resolution = 'audio only';
                } else {
                    $format->resolution = $format->width && $format->height
                        ? "{$format->width}x{$format->height}"
                        : ($format->height ? "{$format->height}p" : 'video');
                }
            }
        }

        $audioTracks = $this->selectAudioTracks($formats, $videoData->language, $maxBytes);
        $videoFormats = $this->selectVideoFormats($formats, $maxBytes);
        $videoData->formats = $this->buildYoutubeFormats($audioTracks, $videoFormats, $maxBytes);

        if (empty($videoData->formats)) {
            throw new TooLargeFileForDownloadException('File to large for download');
        }

        return $videoData;
    }

    /**
     * @param  YoutubeVideoFormatData[]  $formats
     * @return array<int, array{key: string, label: string, is_original: bool, format: YoutubeVideoFormatData}>
     */
    private function selectAudioTracks(array $formats, ?string $videoLanguage, int $maxBytes): array
    {
        $groups = [];
        $videoLanguage = $this->normalizeLanguage($videoLanguage);

        foreach ($formats as $format) {
            if (! $this->isAudioOnly($format)) {
                continue;
            }
            if ($format->filesize !== null && $format->filesize >= $maxBytes) {
                continue;
            }

            $language = $this->normalizeLanguage($format->language);
            $preference = $format->language_preference ?? -1;
            $note = trim((string) ($format->format_note ?? ''));
            $noteLabel = trim(explode(',', $note)[0]);
            $lowerNote = mb_strtolower($note);
            $isOriginal = $preference >= self::AUDIO_ORIGINAL_PREFERENCE
                || str_contains($lowerNote, 'original')
                || str_contains($lowerNote, 'оригинал');
            $label = $this->audioLabel($noteLabel, $language);
            $identity = ($language ?? 'audio').'|'.mb_strtolower($label).'|'.($isOriginal ? '1' : '0');

            if (! isset($groups[$identity])) {
                $groups[$identity] = [
                    'language' => $language,
                    'label' => $label,
                    'is_original' => $isOriginal,
                    'preference' => $preference,
                    'formats' => [],
                ];
            }

            $groups[$identity]['preference'] = max($groups[$identity]['preference'], $preference);
            $groups[$identity]['is_original'] = $groups[$identity]['is_original'] || $isOriginal;
            $groups[$identity]['formats'][] = $format;
        }

        if ($groups === []) {
            return [];
        }

        $originalCandidates = [];
        foreach ($groups as $identity => $group) {
            if ($group['is_original']) {
                $originalCandidates[] = $identity;
            }
        }

        $originalIdentity = null;
        if ($originalCandidates !== []) {
            usort($originalCandidates, function (string $a, string $b) use ($groups, $videoLanguage): int {
                $aLanguageMatch = $videoLanguage !== null && $groups[$a]['language'] === $videoLanguage;
                $bLanguageMatch = $videoLanguage !== null && $groups[$b]['language'] === $videoLanguage;
                if ($aLanguageMatch !== $bLanguageMatch) {
                    return $bLanguageMatch <=> $aLanguageMatch;
                }

                return $groups[$b]['preference'] <=> $groups[$a]['preference'];
            });
            $originalIdentity = $originalCandidates[0];
        } elseif ($videoLanguage !== null) {
            foreach ($groups as $identity => $group) {
                if ($group['language'] === $videoLanguage) {
                    $originalIdentity = $identity;
                    break;
                }
            }
        }

        if ($originalIdentity === null) {
            $identities = array_keys($groups);
            usort($identities, fn (string $a, string $b): int => $groups[$b]['preference'] <=> $groups[$a]['preference']);
            $originalIdentity = $identities[0];
        }

        foreach (array_keys($groups) as $identity) {
            $groups[$identity]['is_original'] = $identity === $originalIdentity;
        }

        uasort($groups, function (array $a, array $b): int {
            if ($a['is_original'] !== $b['is_original']) {
                return $a['is_original'] ? -1 : 1;
            }
            if ($a['preference'] !== $b['preference']) {
                return $b['preference'] <=> $a['preference'];
            }

            return strcmp(mb_strtolower($a['label']), mb_strtolower($b['label']));
        });

        $tracks = [];
        $usedKeys = [];
        foreach ($groups as $group) {
            $baseKey = $this->audioKey($group['language']);
            $key = $baseKey;
            $suffix = 2;
            while (isset($usedKeys[$key])) {
                $key = $baseKey.'-'.$suffix++;
            }
            $usedKeys[$key] = true;

            $best = $this->bestAudioFormat($group['formats'], $maxBytes);
            if ($best === null) {
                continue;
            }

            $tracks[] = [
                'key' => $key,
                'label' => $group['label'],
                'is_original' => $group['is_original'],
                'format' => $best,
            ];
        }

        return $tracks;
    }

    /**
     * @param  YoutubeVideoFormatData[]  $formats
     * @return array<int, array{format: YoutubeVideoFormatData, muxed: bool}>
     */
    private function selectVideoFormats(array $formats, int $maxBytes): array
    {
        $videoOnly = [];
        $muxed = [];

        foreach ($formats as $format) {
            if ($this->isAudioOnly($format)) {
                continue;
            }

            $note = strtolower((string) ($format->format_note ?? ''));
            if (str_contains($note, 'storyboard') || preg_match('/^sb\d+/i', $format->format_id) === 1) {
                continue;
            }

            if ($format->vcodec === null && $format->acodec === null) {
                $videoOnly[] = $format;

                continue;
            }

            if (! $this->hasVideoCodec($format)) {
                continue;
            }

            if ($this->hasAudioCodec($format)) {
                $muxed[] = $format;
            } else {
                $videoOnly[] = $format;
            }
        }

        $useMuxed = $videoOnly === [] && $muxed !== [];
        $pool = $useMuxed ? $muxed : $videoOnly;
        usort($pool, fn (YoutubeVideoFormatData $a, YoutubeVideoFormatData $b): int => ($a->filesize ?? PHP_INT_MAX) <=> ($b->filesize ?? PHP_INT_MAX));

        $selected = [];
        $seenResolutions = [];
        foreach ($pool as $format) {
            if ($format->filesize !== null && $format->filesize >= $maxBytes) {
                continue;
            }
            $resolution = (string) $format->resolution;
            if (isset($seenResolutions[$resolution])) {
                continue;
            }
            $seenResolutions[$resolution] = true;
            $selected[] = ['format' => $format, 'muxed' => $useMuxed];
        }

        return $selected;
    }

    /**
     * @param  array<int, array{key: string, label: string, is_original: bool, format: YoutubeVideoFormatData}>  $audioTracks
     * @param  array<int, array{format: YoutubeVideoFormatData, muxed: bool}>  $videoFormats
     * @return YoutubeVideoFormatData[]
     */
    private function buildYoutubeFormats(array $audioTracks, array $videoFormats, int $maxBytes): array
    {
        $result = [];

        if ($videoFormats !== []) {
            if ($videoFormats[0]['muxed']) {
                foreach ($videoFormats as $entry) {
                    $result[] = clone $entry['format'];
                }
            } elseif ($audioTracks === []) {
                foreach ($videoFormats as $entry) {
                    $fallback = clone $entry['format'];
                    $fallback->resolution = 'no audio '.$entry['format']->resolution;
                    $result[] = $fallback;
                }
            } elseif (count($audioTracks) === 1) {
                $track = $audioTracks[0];
                foreach ($videoFormats as $entry) {
                    $combo = $this->combineVideoWithAudio($entry['format'], $track, $maxBytes);
                    if ($combo !== null) {
                        $result[] = $combo;
                    } else {
                        $fallback = clone $entry['format'];
                        $fallback->resolution = 'no audio '.$entry['format']->resolution;
                        $result[] = $fallback;
                    }
                }
                $result[] = $this->audioOnlyFormat($track);
            } else {
                $combinedResolutions = [];
                foreach ($audioTracks as $track) {
                    foreach ($videoFormats as $entry) {
                        $combo = $this->combineVideoWithAudio($entry['format'], $track, $maxBytes);
                        if ($combo === null) {
                            continue;
                        }
                        $result[] = $combo;
                        $combinedResolutions[$entry['format']->format_id] = true;
                    }
                    $result[] = $this->audioOnlyFormat($track);
                }
                foreach ($videoFormats as $entry) {
                    if (isset($combinedResolutions[$entry['format']->format_id])) {
                        continue;
                    }
                    $fallback = clone $entry['format'];
                    $fallback->resolution = 'no audio '.$entry['format']->resolution;
                    $result[] = $fallback;
                }
            }
        } elseif ($audioTracks !== []) {
            foreach ($audioTracks as $track) {
                $result[] = $this->audioOnlyFormat($track);
            }
        }

        return $result;
    }

    /**
     * @param  array{key: string, label: string, is_original: bool, format: YoutubeVideoFormatData}  $track
     */
    private function combineVideoWithAudio(YoutubeVideoFormatData $video, array $track, int $maxBytes): ?YoutubeVideoFormatData
    {
        $audio = $track['format'];
        $combinedSize = ($video->filesize !== null && $audio->filesize !== null)
            ? $video->filesize + $audio->filesize
            : null;
        if ($combinedSize !== null && $combinedSize > $maxBytes) {
            return null;
        }

        $combo = clone $video;
        $combo->format_id = $video->format_id.'+'.$audio->format_id;
        $combo->filesize = $combinedSize;
        $combo->audio_language = $track['key'];
        $combo->audio_label = $track['label'];
        $combo->audio_is_original = $track['is_original'];

        return $combo;
    }

    /**
     * @param  array{key: string, label: string, is_original: bool, format: YoutubeVideoFormatData}  $track
     */
    private function audioOnlyFormat(array $track): YoutubeVideoFormatData
    {
        $format = clone $track['format'];
        $format->resolution = 'audio only';
        $format->width = null;
        $format->height = null;
        $format->filesize = $track['format']->filesize;
        $format->audio_language = $track['key'];
        $format->audio_label = $track['label'];
        $format->audio_is_original = $track['is_original'];

        return $format;
    }

    /**
     * @param  YoutubeVideoFormatData[]  $formats
     */
    private function bestAudioFormat(array $formats, int $maxBytes): ?YoutubeVideoFormatData
    {
        $candidates = array_values(array_filter(
            $formats,
            fn (YoutubeVideoFormatData $format): bool => $format->filesize === null || $format->filesize < $maxBytes,
        ));

        usort($candidates, function (YoutubeVideoFormatData $a, YoutubeVideoFormatData $b): int {
            $aDrc = str_contains(strtolower((string) $a->format_note), 'drc');
            $bDrc = str_contains(strtolower((string) $b->format_note), 'drc');
            if ($aDrc !== $bDrc) {
                return $aDrc <=> $bDrc;
            }

            return ($b->filesize ?? -1) <=> ($a->filesize ?? -1);
        });

        return $candidates[0] ?? null;
    }

    private function audioLabel(string $noteLabel, ?string $language): string
    {
        $label = preg_replace('/\s*\((?:original|default)\)\s*/i', ' ', $noteLabel) ?? $noteLabel;
        $label = preg_replace('/\s+(?:original|default)\s*$/i', '', $label) ?? $label;
        $label = trim(preg_replace('/\s+/u', ' ', $label) ?? $label);

        if ($label !== '' && ! in_array(strtolower($label), ['low', 'medium', 'high', 'drc'], true)) {
            return $label;
        }

        if ($language !== null) {
            return strtoupper(explode('-', $language)[0]);
        }

        return 'Audio';
    }

    private function audioKey(?string $language): string
    {
        $base = $language !== null ? strtolower($language) : 'audio';
        $key = preg_replace('/[^a-z0-9_-]+/', '-', $base) ?? '';
        $key = trim($key, '-');

        return $key !== '' ? $key : 'audio';
    }

    private function normalizeLanguage(?string $language): ?string
    {
        $language = $language !== null ? strtolower(trim($language)) : null;

        return $language !== null && $language !== '' ? $language : null;
    }

    private function isAudioOnly(YoutubeVideoFormatData $format): bool
    {
        if ($format->resolution === 'audio only') {
            return true;
        }

        if ($format->vcodec === null && $format->acodec === null) {
            return false;
        }

        return $this->hasAudioCodec($format) && ! $this->hasVideoCodec($format);
    }

    private function hasVideoCodec(YoutubeVideoFormatData $format): bool
    {
        return $this->hasCodec($format->vcodec);
    }

    private function hasAudioCodec(YoutubeVideoFormatData $format): bool
    {
        return $this->hasCodec($format->acodec);
    }

    private function hasCodec(?string $codec): bool
    {
        if ($codec === null) {
            return false;
        }

        $codec = strtolower(trim($codec));

        return $codec !== '' && $codec !== 'none';
    }

    public function resolveSoundcloudPlaylistLink(string $rawText): ?string
    {
        $playlistUrl = $this->extractSoundcloudPlaylistUrl($rawText);
        if ($playlistUrl !== null) {
            return $playlistUrl;
        }

        $shortUrl = $this->extractSoundcloudShortUrl($rawText);
        if ($shortUrl === null || SoundcloudTrack::whereShortUrl($shortUrl)->exists()) {
            return null;
        }

        $directLink = $this->resolveSoundcloudShortLink($shortUrl);

        return $directLink !== null ? $this->extractSoundcloudPlaylistUrl($directLink) : null;
    }

    public function resolveSoundcloudProfileLink(string $rawText): ?string
    {
        $profileUrl = $this->extractSoundcloudProfileUrl($rawText);
        if ($profileUrl !== null) {
            return $profileUrl;
        }

        $shortUrl = $this->extractSoundcloudShortUrl($rawText);
        if ($shortUrl === null || SoundcloudTrack::whereShortUrl($shortUrl)->exists()) {
            return null;
        }

        $directLink = $this->resolveSoundcloudShortLink($shortUrl);

        return $directLink !== null ? $this->extractSoundcloudProfileUrl($directLink) : null;
    }

    public function resolveSoundcloudLink(string $rawText): null|string|SoundcloudTrack
    {
        $shortUrl = $this->extractSoundcloudShortUrl($rawText);
        $trackUrl = '';

        if ($shortUrl !== null) {
            if ($existedTrack = SoundcloudTrack::whereShortUrl($shortUrl)->first()) {
                return $existedTrack;
            }

            $directLink = $this->resolveSoundcloudShortLink($shortUrl);
            if ($directLink === null) {
                return null;
            }

            $trackUrl = $this->extractSoundcloudTrackUrl($directLink) ?? '';
            if ($trackUrl !== '' && ($existedTrack = SoundcloudTrack::wherePageUrl($trackUrl)->first())) {
                $existedTrack->update(['short_url' => $shortUrl]);

                return $existedTrack;
            }
        } else {
            $trackUrl = $this->extractSoundcloudTrackUrl($rawText) ?? '';

            if ($trackUrl !== '' && ($existedTrack = SoundcloudTrack::wherePageUrl($trackUrl)->first())) {
                return $existedTrack;
            }
        }
        if (! empty($trackUrl)) {
            return $trackUrl;
        }

        return null;
    }

    private function extractSoundcloudTrackUrl(string $text): ?string
    {
        return preg_match('~https://soundcloud\.com/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+(?=\/?(?:[?#\s]|$))~', $text, $match) === 1
            ? $match[0]
            : null;
    }

    private function extractSoundcloudPlaylistUrl(string $text): ?string
    {
        return preg_match('~https://soundcloud\.com/[A-Za-z0-9_-]+/sets/[A-Za-z0-9_-]+(?=\/?(?:[?#\s]|$))~', $text, $match) === 1
            ? $match[0]
            : null;
    }

    private function extractSoundcloudProfileUrl(string $text): ?string
    {
        if (preg_match('~https://soundcloud\.com/([A-Za-z0-9_-]+)(?=\/?(?:[?#\s]|$))~', $text, $match) !== 1) {
            return null;
        }

        $reserved = [
            'apps', 'charts', 'discover', 'feed', 'groups', 'imprint', 'jobs', 'messages',
            'mobile', 'notifications', 'pages', 'people', 'popular', 'privacy', 'search',
            'sets', 'settings', 'station', 'stream', 'tags', 'terms-of-use', 'upload', 'you',
        ];
        if (in_array(strtolower($match[1]), $reserved, true)) {
            return null;
        }

        return $match[0];
    }

    private function extractSoundcloudShortUrl(string $text): ?string
    {
        return preg_match('~https://on\.soundcloud\.com/[A-Za-z0-9_-]+~', $text, $match) === 1
            ? $match[0]
            : null;
    }

    private function resolveSoundcloudShortLink(string $shortUrl): ?string
    {
        $cacheKey = 'soundcloud:short:'.sha1($shortUrl);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
            ])->connectTimeout(1)->timeout(app(InlineRequestContext::class)->sourceTimeout(10))->get($shortUrl);
        } catch (\Throwable $e) {
            Log::debug('SoundCloud short link resolution failed', ['error' => $e->getMessage()]);

            return null;
        }

        $destination = trim((string) $response->header('Location'));
        if ($destination === '') {
            return null;
        }

        Cache::put($cacheKey, $destination, now()->addMinutes(5));

        return $destination;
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
        /** @var array{tracks: SoundcloudTrackInfoData[], next_offset: int|null} $page */
        $page = Cache::remember('scsearch:v3:'.hash('sha256', json_encode([$rawText, $offset, $limit])), 300, function () use ($rawText, $offset, $limit) {
            $service = $this->ytDlpServiceFactory->soundcloud();
            if ($service instanceof SoundcloudService) {
                return $service->searchPage($rawText, $offset, $limit);
            }

            $tracks = $service->search($rawText, $offset, $limit);

            return [
                'tracks' => $tracks,
                'next_offset' => count($tracks) >= $limit ? $offset + $limit : null,
            ];
        });
        $nextOffset = $page['next_offset'];
        $soundcloud = app(SoundcloudService::class);
        $tracksFromSearch = array_values(array_filter(
            $page['tracks'],
            fn (SoundcloudTrackInfoData $track): bool => ! $soundcloud->isTrackBlocked($track->soundcloud_id),
        ));

        if ($tracksFromSearch === []) {
            return ['tracks' => [], 'next_offset' => $nextOffset];
        }
        SoundcloudSearchTrack::upsert(array_map(fn ($track) => [
            'soundcloud_id' => $track->soundcloud_id,
            'webpage_url' => $track->webpage_url,
        ], $tracksFromSearch), ['soundcloud_id'], ['webpage_url']);
        $cached = SoundcloudTrack::whereIn('soundcloud_id', array_map(fn ($track) => $track->soundcloud_id, $tracksFromSearch))
            ->whereNotNull('file_id')->with('thumbnails')->get()->keyBy('soundcloud_id');

        return [
            'tracks' => array_map(fn ($track) => $cached->get($track->soundcloud_id) ?? $track, $tracksFromSearch),
            'next_offset' => $nextOffset,
        ];
    }
}
