<?php

declare(strict_types=1);

namespace App\Services\YtDlp\Soundcloud;

use App\Data\YtDlp\Soundcloud\SoundcloudPlaylistInfoData;
use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Exceptions\Services\Soundcloud\BadFormatsException;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Services\Telegram\Inline\InlineRequestContext;
use App\Services\YtDlp\Utils\Feeder;
use App\Services\YtDlp\Utils\OutputParser;
use App\Services\YtDlp\YtDlpClient;
use App\Services\YtDlp\YtDlpServiceInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lowel\LaravelServiceMaker\Services\AbstractService;
use RuntimeException;
use Spatie\LaravelData\DataCollection;

/**
 * @implements YtDlpServiceInterface<SoundcloudTrackInfoData>
 */
class SoundcloudService extends AbstractService implements YtDlpServiceInterface
{
    private const CLIENT_ID_CACHE_KEY = 'soundcloud:api-client-id';

    private const BLOCKED_TRACKS_CACHE_KEY = 'soundcloud:drm-blocked';

    private const BLOCKED_TRACKS_LIMIT = 5000;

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
            $error = $processResult->errorOutput();
            if (str_contains(strtolower($error), 'drm protected')) {
                $this->markBlockedFromError($error);

                throw new ProtectedMediaException($error);
            }
            throw new BadFormatsException($error);
        }

        return SoundcloudTrackInfoData::from($processResult->output());
    }

    public function getPlaylistInfo(string $url): SoundcloudPlaylistInfoData
    {
        $this->assertPlaylistUrl($url);

        try {
            return $this->playlistViaApi($url);
        } catch (\Throwable $e) {
            Log::warning('SoundCloud API playlist resolution failed, falling back to yt-dlp', ['error' => $e->getMessage()]);

            return $this->playlistViaYtDlp($url);
        }
    }

    public function getProfileInfo(string $url): SoundcloudPlaylistInfoData
    {
        $this->assertProfileUrl($url);

        return $this->profileViaApi($url);
    }

    private function profileViaApi(string $url): SoundcloudPlaylistInfoData
    {
        $deadline = microtime(true) + $this->requestBudget();
        $baseUrl = rtrim((string) config('services.soundcloud.base_url', 'https://api-v2.soundcloud.com'), '/');
        $clientId = $this->resolveClientId();

        $response = $this->soundcloudHttp($this->remainingBudget($deadline))
            ->acceptJson()
            ->get($baseUrl.'/resolve?'.http_build_query([
                'url' => $url,
                'client_id' => $clientId,
            ]));

        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::CLIENT_ID_CACHE_KEY);
            $clientId = $this->resolveClientId(true);
            $response = $this->soundcloudHttp($this->remainingBudget($deadline))
                ->acceptJson()
                ->get($baseUrl.'/resolve?'.http_build_query([
                    'url' => $url,
                    'client_id' => $clientId,
                ]));
        }

        if (! $response->successful()) {
            throw new BadFormatsException('SoundCloud profile resolve failed: HTTP '.$response->status());
        }

        $user = $response->json();
        if (! is_array($user) || ($user['kind'] ?? null) !== 'user' || ! is_numeric($user['id'] ?? null)) {
            throw new BadFormatsException('SoundCloud profile resolve returned an invalid payload');
        }

        $userId = (int) $user['id'];
        $limit = max(1, (int) config('ytdlp.profile_max_tracks', 100));
        $fetchTarget = $limit + 1;
        $scanLimit = max($fetchTarget * 4, 200);

        $tracks = [];
        $scanned = 0;
        $pages = 0;
        $nextUrl = $baseUrl.'/users/'.$userId.'/tracks?'.http_build_query([
            'limit' => 50,
            'linked_partitioning' => 1,
        ]);

        while ($nextUrl !== null && count($tracks) < $fetchTarget && $scanned < $scanLimit && $pages < 20) {
            if ($pages > 0 && $deadline - microtime(true) < 0.3) {
                break;
            }
            $pages++;

            $pageUrl = $this->withClientId($nextUrl, $clientId);
            $pageResponse = $this->soundcloudHttp($this->remainingBudget($deadline))
                ->acceptJson()
                ->get($pageUrl);

            if (in_array($pageResponse->status(), [401, 403], true)) {
                Cache::forget(self::CLIENT_ID_CACHE_KEY);
                $clientId = $this->resolveClientId(true);
                $pageResponse = $this->soundcloudHttp($this->remainingBudget($deadline))
                    ->acceptJson()
                    ->get($this->withClientId($nextUrl, $clientId));
            }

            if (! $pageResponse->successful()) {
                throw new BadFormatsException('SoundCloud profile tracks request failed: HTTP '.$pageResponse->status());
            }

            $page = $pageResponse->json();
            if (! is_array($page)) {
                throw new BadFormatsException('SoundCloud profile tracks returned an invalid payload');
            }

            $collection = is_array($page['collection'] ?? null) ? $page['collection'] : [];
            foreach ($collection as $item) {
                if ($scanned >= $scanLimit || count($tracks) >= $fetchTarget) {
                    break;
                }
                if (! is_array($item)) {
                    continue;
                }
                $scanned++;
                $track = $this->mapApiTrack($item);
                if ($track !== null && ! isset($tracks[$track->soundcloud_id])) {
                    $tracks[$track->soundcloud_id] = $track;
                }
            }

            $next = $page['next_href'] ?? null;
            $nextUrl = is_string($next) && str_starts_with($next, $baseUrl.'/') ? $next : null;
        }

        $username = trim((string) ($user['username'] ?? ''));
        $fullName = trim((string) ($user['full_name'] ?? ''));
        $title = $fullName !== '' ? $fullName : ($username !== '' ? $username : 'SoundCloud profile');
        $uploader = $username !== '' ? $username : $title;
        $webpageUrl = trim((string) ($user['permalink_url'] ?? ''));
        if ($webpageUrl === '') {
            $webpageUrl = $url;
        }
        $trackCount = is_numeric($user['track_count'] ?? null) ? (int) $user['track_count'] : null;

        return new SoundcloudPlaylistInfoData(
            title: $title,
            uploader: $uploader,
            webpage_url: $webpageUrl,
            tracks: new DataCollection(SoundcloudTrackInfoData::class, array_values($tracks)),
            available: $trackCount !== null && $trackCount > 0 ? $trackCount : null,
        );
    }

    private function withClientId(string $url, string $clientId): string
    {
        $parts = explode('?', $url, 2);
        parse_str($parts[1] ?? '', $query);
        $query['client_id'] = $clientId;

        return $parts[0].'?'.http_build_query($query);
    }

    private function playlistViaApi(string $url): SoundcloudPlaylistInfoData
    {
        $deadline = microtime(true) + $this->requestBudget();
        $baseUrl = rtrim((string) config('services.soundcloud.base_url', 'https://api-v2.soundcloud.com'), '/');
        $clientId = $this->resolveClientId();

        $fetch = fn (string $clientId) => $this->soundcloudHttp($this->remainingBudget($deadline))
            ->acceptJson()
            ->get($baseUrl.'/resolve', [
                'url' => $url,
                'client_id' => $clientId,
            ]);

        $response = $fetch($clientId);
        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::CLIENT_ID_CACHE_KEY);
            $clientId = $this->resolveClientId(true);
            $response = $fetch($clientId);
        }

        if (! $response->successful()) {
            throw new BadFormatsException('SoundCloud playlist resolve failed: HTTP '.$response->status());
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new BadFormatsException('SoundCloud playlist resolve returned an invalid payload');
        }

        $items = is_array($payload['tracks'] ?? null) ? $payload['tracks'] : [];
        $originalById = [];
        $orderedIds = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! is_numeric($item['id'] ?? null)) {
                continue;
            }
            $id = (int) $item['id'];
            if ($id <= 0 || isset($originalById[$id])) {
                continue;
            }
            $originalById[$id] = $item;
            $orderedIds[] = $id;
        }

        $limit = max(1, (int) config('ytdlp.playlist_max_tracks', 50));
        $scanIds = array_slice($orderedIds, 0, max($limit * 4, 200));
        $detailedById = $this->fetchApiTracksByIds($scanIds, $baseUrl, $clientId, $deadline);

        $tracks = [];
        foreach ($scanIds as $id) {
            $item = $detailedById[$id] ?? $originalById[$id];
            $track = $this->mapApiTrack($item);
            if ($track !== null && ! isset($tracks[$track->soundcloud_id])) {
                $tracks[$track->soundcloud_id] = $track;
            }
        }

        $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
        $uploader = trim((string) ($user['full_name'] ?? ''));
        if ($uploader === '') {
            $uploader = trim((string) ($user['username'] ?? ''));
        }
        if ($uploader === '') {
            $uploader = 'Unknown';
        }

        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            $title = 'SoundCloud playlist';
        }

        $webpageUrl = trim((string) ($payload['permalink_url'] ?? ''));
        if ($webpageUrl === '') {
            $webpageUrl = $url;
        }

        return new SoundcloudPlaylistInfoData(
            title: $title,
            uploader: $uploader,
            webpage_url: $webpageUrl,
            tracks: new DataCollection(SoundcloudTrackInfoData::class, array_values($tracks)),
        );
    }

    /**
     * SoundCloud playlist resolve only returns full objects for the first few tracks
     * and stubs for the rest, so fetch complete track metadata in batches of 50.
     *
     * @param  int[]  $ids
     * @return array<int, array<string, mixed>>
     */
    private function fetchApiTracksByIds(array $ids, string $baseUrl, string &$clientId, float $deadline): array
    {
        $tracks = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            if ($tracks !== [] && $deadline - microtime(true) < 0.3) {
                break;
            }

            $fetch = fn (string $clientId) => $this->soundcloudHttp($this->remainingBudget($deadline))
                ->acceptJson()
                ->get($baseUrl.'/tracks', [
                    'ids' => implode(',', $chunk),
                    'client_id' => $clientId,
                ]);

            $response = $fetch($clientId);
            if (in_array($response->status(), [401, 403], true)) {
                Cache::forget(self::CLIENT_ID_CACHE_KEY);
                $clientId = $this->resolveClientId(true);
                $response = $fetch($clientId);
            }

            if (! $response->successful()) {
                throw new BadFormatsException('SoundCloud playlist tracks request failed: HTTP '.$response->status());
            }

            $batch = $response->json();
            if (! is_array($batch)) {
                throw new BadFormatsException('SoundCloud playlist tracks returned an invalid payload');
            }

            foreach ($batch as $item) {
                if (! is_array($item) || ! is_numeric($item['id'] ?? null)) {
                    continue;
                }
                $tracks[(int) $item['id']] = $item;
            }
        }

        return $tracks;
    }

    private function playlistViaYtDlp(string $url): SoundcloudPlaylistInfoData
    {
        $processResult = app(YtDlpClient::class)->run(
            [
                '-J',
                '--flat-playlist',
                '--match-filter',
                'duration > 31 & availability != premium_only',
                '--no-warnings',
                '--',
                $url,
            ],
            timeout: (int) config('ytdlp.metadata_timeout', 90),
            inlineAware: true,
        );

        if ($processResult->failed()) {
            $error = $processResult->errorOutput();
            if (str_contains(strtolower($error), 'drm protected')) {
                throw new ProtectedMediaException($error);
            }
            throw new BadFormatsException($error);
        }

        $payload = json_decode($processResult->output(), true);
        if (! is_array($payload)) {
            throw new BadFormatsException('SoundCloud playlist returned an invalid payload');
        }

        $tracks = [];
        foreach (is_array($payload['entries'] ?? null) ? $payload['entries'] : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            try {
                $track = SoundcloudTrackInfoData::from($entry);
            } catch (\Throwable) {
                continue;
            }
            if ($track->soundcloud_id <= 0 || $this->isTrackBlocked($track->soundcloud_id)) {
                continue;
            }
            if ($track->webpage_url === '' || ! str_starts_with($track->webpage_url, 'https://soundcloud.com/')) {
                continue;
            }
            if (! isset($tracks[$track->soundcloud_id])) {
                $tracks[$track->soundcloud_id] = $track;
            }
        }

        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            $title = 'SoundCloud playlist';
        }
        $uploader = trim((string) ($payload['uploader'] ?? ''));
        if ($uploader === '') {
            $uploader = 'Unknown';
        }

        return new SoundcloudPlaylistInfoData(
            title: $title,
            uploader: $uploader,
            webpage_url: $url,
            tracks: new DataCollection(SoundcloudTrackInfoData::class, array_values($tracks)),
        );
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
            $error = $result->errorOutput();
            $this->markBlockedFromError($error);

            throw new ProtectedMediaException($error);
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
        return $this->searchPage($searchText, $offset, $limit)['tracks'];
    }

    /**
     * @return array{tracks: SoundcloudTrackInfoData[], next_offset: int|null}
     */
    public function searchPage(string $searchText, int $offset, int $limit = 20): array
    {
        try {
            return $this->searchViaApi($searchText, $offset, $limit);
        } catch (\Throwable $e) {
            Log::warning('SoundCloud API search failed, falling back to yt-dlp', ['error' => $e->getMessage()]);

            return $this->searchViaYtDlp($searchText, $offset, $limit);
        }
    }

    /**
     * SoundCloud API v2 search is ~0.3-0.5s warm and avoids yt-dlp's per-item
     * thumbnail HEAD requests (which made scsearch take 7-11s).
     *
     * @return array{tracks: SoundcloudTrackInfoData[], next_offset: int|null}
     */
    private function searchViaApi(string $searchText, int $offset, int $limit): array
    {
        $deadline = microtime(true) + $this->requestBudget();
        $baseUrl = rtrim((string) config('services.soundcloud.base_url', 'https://api-v2.soundcloud.com'), '/');
        $clientId = $this->resolveClientId();
        $currentOffset = max(0, $offset);

        $fetch = function (string $clientId, int $pageOffset) use ($baseUrl, $searchText, $limit, $deadline) {
            return $this->soundcloudHttp($this->remainingBudget($deadline))
                ->acceptJson()
                ->get($baseUrl.'/search/tracks', [
                    'q' => $searchText,
                    'client_id' => $clientId,
                    'limit' => $limit,
                    'offset' => $pageOffset,
                    'linked_partitioning' => 1,
                ]);
        };

        for ($page = 0; $page < 4; $page++) {
            $response = $fetch($clientId, $currentOffset);
            if (in_array($response->status(), [401, 403], true)) {
                Cache::forget(self::CLIENT_ID_CACHE_KEY);
                $clientId = $this->resolveClientId(true);
                $response = $fetch($clientId, $currentOffset);
            }

            if (! $response->successful()) {
                throw new BadFormatsException('SoundCloud API search failed: HTTP '.$response->status());
            }

            $payload = $response->json();
            $items = is_array($payload) ? ($payload['collection'] ?? null) : null;
            if (! is_array($items)) {
                throw new BadFormatsException('SoundCloud API search returned an invalid payload');
            }

            $tracks = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $track = $this->mapApiTrack($item);
                if ($track !== null) {
                    $tracks[] = $track;
                }
            }

            $nextOffset = $this->nextSearchOffset($payload, $currentOffset, count($items), $limit);
            if ($tracks !== [] || $nextOffset === null || $nextOffset <= $currentOffset) {
                return [
                    'tracks' => array_slice($tracks, 0, $limit),
                    'next_offset' => $nextOffset,
                ];
            }

            if ($deadline - microtime(true) < 0.3) {
                return ['tracks' => [], 'next_offset' => $nextOffset];
            }

            $currentOffset = $nextOffset;
        }

        return ['tracks' => [], 'next_offset' => null];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function nextSearchOffset(array $payload, int $currentOffset, int $itemCount, int $limit): ?int
    {
        $nextHref = $payload['next_href'] ?? null;
        if (is_string($nextHref) && $nextHref !== '') {
            parse_str((string) parse_url($nextHref, PHP_URL_QUERY), $query);
            if (isset($query['offset']) && is_numeric($query['offset'])) {
                $nextOffset = (int) $query['offset'];

                return $nextOffset > $currentOffset ? $nextOffset : null;
            }

            return $currentOffset + $limit;
        }

        return $itemCount >= $limit ? $currentOffset + $limit : null;
    }

    /**
     * @return array{tracks: SoundcloudTrackInfoData[], next_offset: int|null}
     */
    private function searchViaYtDlp(string $searchText, int $offset, int $limit): array
    {
        $total = $offset + $limit;

        $arguments = [
            '-J',
            '--match-filter',
            'duration > 31 & availability != premium_only',
            '--playlist-start',
            (string) ($offset + 1),
            '--flat-playlist',
            "scsearch{$total}:{$searchText}",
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
        $rawCount = 0;

        foreach (json_decode($processResult->output(), true)['entries'] ?? [] as $metadata) {
            if (is_array($metadata)) {
                $rawCount++;
                $track = SoundcloudTrackInfoData::from($metadata);
                if (! $this->isTrackBlocked($track->soundcloud_id)) {
                    $metadataCollection[] = $track;
                }
            }
        }

        return [
            'tracks' => $metadataCollection,
            'next_offset' => $rawCount >= $limit ? $offset + $limit : null,
        ];
    }

    private function resolveClientId(bool $refresh = false): string
    {
        $configured = config('services.soundcloud.client_id');
        if (is_string($configured) && preg_match('/^[0-9a-zA-Z]{32}$/', $configured) === 1) {
            return $configured;
        }

        if (! $refresh) {
            $cached = Cache::get(self::CLIENT_ID_CACHE_KEY);
            if (is_string($cached) && preg_match('/^[0-9a-zA-Z]{32}$/', $cached) === 1) {
                return $cached;
            }
        }

        $clientId = $this->scrapeClientId();
        Cache::put(self::CLIENT_ID_CACHE_KEY, $clientId, now()->addHours(12));

        return $clientId;
    }

    private function scrapeClientId(): string
    {
        $deadline = microtime(true) + $this->requestBudget();
        $response = $this->soundcloudHttp($this->remainingBudget($deadline))->get('https://soundcloud.com/');
        if (! $response->successful()) {
            throw new BadFormatsException('Unable to load SoundCloud main page');
        }

        preg_match_all('/<script[^>]+src="([^"]+)"/', $response->body(), $matches);
        $scripts = array_reverse($matches[1]);

        foreach (array_slice($scripts, 0, 12) as $scriptUrl) {
            $remaining = $this->remainingBudget($deadline);
            if ($remaining < 0.3) {
                break;
            }
            $asset = $this->soundcloudHttp($remaining)->get($scriptUrl);
            if (! $asset->successful()) {
                continue;
            }
            if (preg_match('/client_id\s*:\s*"([0-9a-zA-Z]{32})"/', $asset->body(), $match) === 1) {
                return $match[1];
            }
        }

        throw new BadFormatsException('Unable to extract SoundCloud client_id');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function mapApiTrack(array $item): ?SoundcloudTrackInfoData
    {
        $id = $item['id'] ?? null;
        if (! is_numeric($id)) {
            return null;
        }
        if ($this->isTrackBlocked((int) $id)) {
            return null;
        }

        $durationMs = $item['full_duration'] ?? $item['duration'] ?? null;
        $durationMs = is_numeric($durationMs) ? (float) $durationMs : null;
        if ($durationMs !== null && $durationMs < 31000) {
            return null;
        }
        if (($item['streamable'] ?? true) === false || ($item['policy'] ?? null) === 'BLOCK') {
            return null;
        }
        if (! $this->hasPlayableTranscoding($item)) {
            $transcodings = is_array($item['media']['transcodings'] ?? null) ? $item['media']['transcodings'] : [];
            if ($this->isEncryptedOnlyTranscodings($transcodings)) {
                $this->markTrackBlocked($id);
            }

            return null;
        }

        $user = is_array($item['user'] ?? null) ? $item['user'] : [];
        $title = trim((string) ($item['title'] ?? ''));
        if ($title === '') {
            return null;
        }

        $permalink = trim((string) ($item['permalink_url'] ?? ''));
        if ($permalink === '' || ! str_starts_with($permalink, 'https://soundcloud.com/')) {
            $userPermalink = trim((string) ($user['permalink'] ?? ''));
            $trackPermalink = trim((string) ($item['permalink'] ?? ''));
            if ($userPermalink === '' || $trackPermalink === '') {
                return null;
            }
            $permalink = "https://soundcloud.com/{$userPermalink}/{$trackPermalink}";
        }

        $uploader = trim((string) ($user['full_name'] ?? ''));
        if ($uploader === '') {
            $uploader = trim((string) ($user['username'] ?? ''));
        }
        if ($uploader === '') {
            $uploader = 'Unknown';
        }

        $createdAt = trim((string) ($item['created_at'] ?? ''));
        $timestamp = $createdAt !== '' ? strtotime($createdAt) : false;
        $genre = trim((string) ($item['genre'] ?? ''));
        $tagList = trim((string) ($item['tag_list'] ?? ''));
        $publisherArtist = trim((string) ($item['publisher_metadata']['artist'] ?? ''));
        $artwork = $item['artwork_url'] ?? ($user['avatar_url'] ?? null);

        return SoundcloudTrackInfoData::from([
            'id' => (int) $id,
            'uploader' => $uploader,
            'uploader_id' => isset($user['id']) && is_numeric($user['id']) ? (int) $user['id'] : null,
            'timestamp' => is_int($timestamp) ? $timestamp : null,
            'title' => $title,
            'track' => $title,
            'description' => is_string($item['description'] ?? null) ? $item['description'] : null,
            'thumbnails' => $this->mapThumbnails(is_string($artwork) ? $artwork : null),
            'duration' => $durationMs !== null ? $durationMs / 1000 : null,
            'genres' => $genre !== '' ? [$genre] : [],
            'tags' => $tagList !== '' ? array_values(array_filter(preg_split('/\s+/u', $tagList) ?: [])) : [],
            'artists' => $publisherArtist !== '' ? [$publisherArtist] : ($uploader !== 'Unknown' ? [$uploader] : []),
            'formats' => null,
            'webpage_url' => $permalink,
            'page_url' => $permalink,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mapThumbnails(?string $url): array
    {
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            return [];
        }

        if (preg_match('/^(https:\/\/[^?]+?)-(?:large|t\d+x\d+|small|tiny|mini|badge|crop|original)\.(jpe?g|png|webp)$/i', $url, $match) !== 1) {
            return [['url' => $url, 'width' => null, 'height' => null, 'resolution' => null]];
        }

        $base = $match[1];
        $ext = strtolower($match[2]);

        return [
            ['url' => $base.'-t300x300.'.$ext, 'width' => 300, 'height' => 300, 'resolution' => '300x300'],
            ['url' => $base.'-t500x500.'.$ext, 'width' => 500, 'height' => 500, 'resolution' => '500x500'],
        ];
    }

    private function soundcloudHttp(?float $timeout = null): PendingRequest
    {
        $timeout ??= $this->requestBudget();

        return Http::withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Safari/537.36',
        ])->connectTimeout(1)->timeout(max(0.5, $timeout));
    }

    private function requestBudget(): float
    {
        $context = app(InlineRequestContext::class);

        return $context->active() ? max(0.5, min(4.0, $context->remaining() - 2)) : 10.0;
    }

    private function remainingBudget(float $deadline): float
    {
        return max(0.3, $deadline - microtime(true));
    }

    public function isTrackBlocked(int $soundcloudId): bool
    {
        if ($soundcloudId <= 0) {
            return false;
        }

        $blocked = Cache::get(self::BLOCKED_TRACKS_CACHE_KEY, []);

        return is_array($blocked) && array_key_exists($soundcloudId, $blocked);
    }

    public function coverUrl(string $trackUrl): ?string
    {
        $cached = Cache::get('soundcloud:cover:'.md5($trackUrl));

        return is_string($cached) && $cached !== '' ? $cached : null;
    }

    /**
     * @param  array<string, mixed>  $track
     */
    private function rememberCoverUrl(string $trackUrl, array $track): void
    {
        $artwork = $track['artwork_url'] ?? null;
        if (! is_string($artwork) || ! str_starts_with($artwork, 'https://')) {
            $user = is_array($track['user'] ?? null) ? $track['user'] : [];
            $artwork = $user['avatar_url'] ?? null;
        }
        if (! is_string($artwork) || ! str_starts_with($artwork, 'https://')) {
            return;
        }

        $thumbnails = $this->mapThumbnails($artwork);
        $url = null;
        foreach ($thumbnails as $thumbnail) {
            if (is_string($thumbnail['url'] ?? null)) {
                $url = $thumbnail['url'];
            }
        }

        if ($url !== null) {
            Cache::put('soundcloud:cover:'.md5($trackUrl), $url, 3600);
        }
    }

    public function streamUrl(string $trackUrl): string
    {
        $this->assertTrackUrl($trackUrl);

        return Cache::remember('stream:'.md5($trackUrl), 3600, function () use ($trackUrl) {
            try {
                return $this->streamUrlViaApi($trackUrl);
            } catch (ProtectedMediaException $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::debug('SoundCloud API stream resolution failed, falling back to yt-dlp', [
                    'url' => $trackUrl,
                    'error' => $e->getMessage(),
                ]);

                return $this->streamUrlViaYtDlp($trackUrl);
            }
        });
    }

    private function streamUrlViaApi(string $trackUrl): string
    {
        $deadline = microtime(true) + $this->requestBudget();
        $baseUrl = rtrim((string) config('services.soundcloud.base_url', 'https://api-v2.soundcloud.com'), '/');
        $clientId = $this->resolveClientId();

        $fetchTrack = fn (string $clientId) => $this->soundcloudHttp($this->remainingBudget($deadline))
            ->acceptJson()
            ->get($baseUrl.'/resolve', [
                'url' => $trackUrl,
                'client_id' => $clientId,
            ]);

        $response = $fetchTrack($clientId);
        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::CLIENT_ID_CACHE_KEY);
            $clientId = $this->resolveClientId(true);
            $response = $fetchTrack($clientId);
        }

        if (! $response->successful()) {
            throw new BadFormatsException('SoundCloud resolve failed: HTTP '.$response->status());
        }

        $track = $response->json();
        if (! is_array($track)) {
            throw new BadFormatsException('SoundCloud resolve returned an invalid payload');
        }
        $this->rememberCoverUrl($trackUrl, $track);
        if (is_numeric($track['id'] ?? null) && $this->isTrackBlocked((int) $track['id'])) {
            throw new ProtectedMediaException('SoundCloud track is DRM protected');
        }
        if (($track['streamable'] ?? true) === false || ($track['policy'] ?? null) === 'BLOCK') {
            $this->markTrackBlocked($track['id'] ?? null);

            throw new ProtectedMediaException('SoundCloud track is not streamable');
        }

        $transcodings = is_array($track['media']['transcodings'] ?? null) ? $track['media']['transcodings'] : [];
        $transcoding = $this->selectPreviewTranscoding($transcodings);
        if ($transcoding === null) {
            if ($this->isEncryptedOnlyTranscodings($transcodings)) {
                $this->markTrackBlocked($track['id'] ?? null);

                throw new ProtectedMediaException('SoundCloud track uses DRM-protected stream');
            }

            throw new BadFormatsException('SoundCloud track has no playable transcoding');
        }

        $transcodingUrl = (string) ($transcoding['url'] ?? '');
        $authorization = is_string($track['track_authorization'] ?? null) ? $track['track_authorization'] : '';

        $fetchStream = fn (string $clientId) => $this->soundcloudHttp($this->remainingBudget($deadline))
            ->acceptJson()
            ->get($transcodingUrl, array_filter([
                'client_id' => $clientId,
                'track_authorization' => $authorization !== '' ? $authorization : null,
            ], fn (mixed $value): bool => $value !== null));

        $streamResponse = $fetchStream($clientId);
        if (in_array($streamResponse->status(), [401, 403], true)) {
            Cache::forget(self::CLIENT_ID_CACHE_KEY);
            $clientId = $this->resolveClientId(true);
            $streamResponse = $fetchStream($clientId);
        }

        if (! $streamResponse->successful()) {
            throw new BadFormatsException('SoundCloud stream resolve failed: HTTP '.$streamResponse->status());
        }

        $streamUrl = $streamResponse->json('url');
        if (! is_string($streamUrl) || ! str_starts_with($streamUrl, 'https://')) {
            throw new BadFormatsException('SoundCloud stream URL is missing');
        }

        return $streamUrl;
    }

    private function streamUrlViaYtDlp(string $trackUrl): string
    {
        $result = app(YtDlpClient::class)->run(
            ['-g', '--', $trackUrl],
            timeout: 20,
        );

        if (! $result->successful()) {
            $error = $result->errorOutput();
            if (str_contains(strtolower($error), 'drm protected')) {
                $this->markBlockedFromError($error);

                throw new ProtectedMediaException($error);
            }

            throw new RuntimeException($error);
        }

        return trim($result->output());
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    private function hasPlayableTranscoding(array $item): bool
    {
        if (! isset($item['media']) || ! is_array($item['media']) || ! array_key_exists('transcodings', $item['media'])) {
            return true;
        }

        $transcodings = is_array($item['media']['transcodings'] ?? null) ? $item['media']['transcodings'] : [];

        return $this->selectPreviewTranscoding($transcodings) !== null;
    }

    /**
     * @param  array<array-key, mixed>  $transcodings
     */
    private function isEncryptedOnlyTranscodings(array $transcodings): bool
    {
        if ($transcodings === []) {
            return false;
        }

        foreach ($transcodings as $transcoding) {
            if (! is_array($transcoding)) {
                return false;
            }
            $protocol = strtolower(trim((string) ($transcoding['format']['protocol'] ?? '')));
            if (! str_contains($protocol, 'encrypted')) {
                return false;
            }
        }

        return true;
    }

    private function markBlockedFromError(string $error): void
    {
        if (preg_match('/\[soundcloud\]\s+(\d+):/i', $error, $matches) === 1) {
            $this->markTrackBlocked($matches[1]);
        }
    }

    private function markTrackBlocked(mixed $soundcloudId): void
    {
        if (! is_numeric($soundcloudId)) {
            return;
        }
        $id = (int) $soundcloudId;
        if ($id <= 0 || $this->isTrackBlocked($id)) {
            return;
        }

        $blocked = Cache::get(self::BLOCKED_TRACKS_CACHE_KEY, []);
        if (! is_array($blocked)) {
            $blocked = [];
        }
        $blocked[$id] = time();
        if (count($blocked) > self::BLOCKED_TRACKS_LIMIT) {
            asort($blocked);
            $blocked = array_slice($blocked, -self::BLOCKED_TRACKS_LIMIT, null, true);
        }
        Cache::forever(self::BLOCKED_TRACKS_CACHE_KEY, $blocked);
    }

    /**
     * @param  array<array-key, mixed>  $transcodings
     * @return array<string, mixed>|null
     */
    private function selectPreviewTranscoding(array $transcodings): ?array
    {
        $usable = [];
        foreach ($transcodings as $transcoding) {
            if (! is_array($transcoding)) {
                continue;
            }
            $url = $transcoding['url'] ?? null;
            $protocol = strtolower(trim((string) ($transcoding['format']['protocol'] ?? '')));
            if (! is_string($url) || $url === '' || $protocol === '' || str_contains($protocol, 'encrypted')) {
                continue;
            }
            if (! in_array($protocol, ['progressive', 'hls'], true)) {
                continue;
            }
            $usable[] = $transcoding;
        }

        if ($usable === []) {
            return null;
        }

        $rank = function (array $transcoding): array {
            $protocol = strtolower(trim((string) ($transcoding['format']['protocol'] ?? '')));
            $preset = strtolower(trim((string) ($transcoding['preset'] ?? '')));
            $presetRank = match ($preset) {
                'mp3_128', 'aac_160k' => 0,
                'aac_96k', 'mp3_64' => 1,
                default => 2,
            };

            return [$protocol === 'progressive' ? 0 : 1, $presetRank, $preset];
        };

        usort($usable, fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        return $usable[0];
    }

    private function assertTrackUrl(string $url): void
    {
        if (! preg_match('~^https://soundcloud\.com/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+(?:[?#].*)?$~D', $url)) {
            throw new BadFormatsException('Invalid SoundCloud track URL');
        }
    }

    private function assertPlaylistUrl(string $url): void
    {
        if (! preg_match('~^https://soundcloud\.com/[A-Za-z0-9_-]+/sets/[A-Za-z0-9_-]+(?:[?#].*)?$~D', $url)) {
            throw new BadFormatsException('Invalid SoundCloud playlist URL');
        }
    }

    private function assertProfileUrl(string $url): void
    {
        if (! preg_match('~^https://soundcloud\.com/[A-Za-z0-9_-]+/?(?:[?#].*)?$~D', $url)) {
            throw new BadFormatsException('Invalid SoundCloud profile URL');
        }
    }
}
