<?php

use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use App\Services\YtDlp\Tiktok\TiktokService;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

it('recognizes TikTok share links and rejects lookalike domains', function () {
    $service = new TiktokService;
    expect($service->resolveLink('Watch https://vm.tiktok.com/ABC/'))->toBe('https://vm.tiktok.com/ABC/')
        ->and($service->resolveLink('https://www.tiktok.com/@user/video/123'))->toBe('https://www.tiktok.com/@user/video/123')
        ->and($service->resolveLink('https://tiktok.com.evil.test/video/123'))->toBeNull()
        ->and($service->resolveLink('https://evil.test/tiktok.com/video/123'))->toBeNull();
});

it('searches SoundCloud through API without spawning yt-dlp', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('a', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    $query = 'music " $(touch /tmp/should-not-exist)';
    Http::fake([
        'api-v2.soundcloud.com/search/tracks*' => Http::response(['collection' => [[
            'id' => 12345,
            'title' => 'Search Track',
            'permalink_url' => 'https://soundcloud.com/artist/search-track',
            'duration' => 180000,
            'full_duration' => 180500,
            'streamable' => true,
            'policy' => 'ALLOW',
            'created_at' => '2026-01-01T00:00:00Z',
            'artwork_url' => 'https://i1.sndcdn.com/artworks-abc-large.jpg',
            'user' => ['id' => 7, 'username' => 'Artist', 'full_name' => 'Artist Name'],
            'genre' => 'Electronic',
            'tag_list' => 'one two',
            'publisher_metadata' => ['artist' => 'Artist'],
            'description' => 'Track description',
        ], [
            'id' => 999,
            'title' => 'Short Track',
            'permalink_url' => 'https://soundcloud.com/artist/short',
            'duration' => 10000,
        ]]]),
    ]);
    Process::fake();

    $tracks = (new SoundcloudService)->search($query, 0, 20);

    expect($tracks)->toHaveCount(1)
        ->and($tracks[0]->soundcloud_id)->toBe(12345)
        ->and($tracks[0]->title)->toBe('Search Track')
        ->and($tracks[0]->uploader)->toBe('Artist Name')
        ->and($tracks[0]->duration)->toBe(180.5)
        ->and($tracks[0]->webpage_url)->toBe('https://soundcloud.com/artist/search-track')
        ->and($tracks[0]->thumbnails?->count())->toBe(2);
    Process::assertNothingRan();
    Http::assertSent(function ($request) use ($query) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);

        return str_contains($request->url(), 'api-v2.soundcloud.com/search/tracks')
            && ($params['q'] ?? null) === $query
            && ($params['client_id'] ?? null) === str_repeat('a', 32);
    });
});

it('skips SoundCloud search results that only expose DRM encrypted audio', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('a', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    Http::fake([
        'api-v2.soundcloud.com/search/tracks*' => Http::response(['collection' => [[
            'id' => 11,
            'title' => 'Playable Track',
            'permalink_url' => 'https://soundcloud.com/artist/playable',
            'duration' => 180000,
            'streamable' => true,
            'policy' => 'ALLOW',
            'user' => ['id' => 1, 'username' => 'Artist'],
            'media' => ['transcodings' => [[
                'url' => 'https://api-v2.soundcloud.com/media/playable/stream/hls',
                'preset' => 'aac_160k',
                'format' => ['protocol' => 'hls'],
            ]]],
        ], [
            'id' => 12,
            'title' => 'DRM Track',
            'permalink_url' => 'https://soundcloud.com/artist/drm',
            'duration' => 180000,
            'streamable' => true,
            'policy' => 'MONETIZE',
            'user' => ['id' => 2, 'username' => 'Label'],
            'media' => ['transcodings' => [[
                'url' => 'https://api-v2.soundcloud.com/media/drm/stream/cbc-encrypted-hls',
                'preset' => 'aac_160k',
                'format' => ['protocol' => 'cbc-encrypted-hls'],
            ]]],
        ], [
            'id' => 13,
            'title' => 'Short DRM Track',
            'permalink_url' => 'https://soundcloud.com/artist/short',
            'duration' => 10000,
        ]]]),
    ]);
    Process::fake();

    $tracks = (new SoundcloudService)->search('test', 0, 20);

    expect($tracks)->toHaveCount(1)
        ->and($tracks[0]->title)->toBe('Playable Track');
    Process::assertNothingRan();
});

it('keeps SoundCloud search pagination when DRM filtering shrinks a page', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('a', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    Http::fake([
        'api-v2.soundcloud.com/search/tracks*' => Http::response([
            'collection' => [[
                'id' => 21,
                'title' => 'Playable Track',
                'permalink_url' => 'https://soundcloud.com/artist/playable',
                'duration' => 180000,
                'streamable' => true,
                'policy' => 'ALLOW',
                'user' => ['id' => 1, 'username' => 'Artist'],
            ], [
                'id' => 22,
                'title' => 'DRM Track',
                'permalink_url' => 'https://soundcloud.com/artist/drm',
                'duration' => 180000,
                'streamable' => true,
                'policy' => 'MONETIZE',
                'user' => ['id' => 2, 'username' => 'Label'],
                'media' => ['transcodings' => [[
                    'url' => 'https://api-v2.soundcloud.com/media/drm/stream/cbc-encrypted-hls',
                    'preset' => 'aac_160k',
                    'format' => ['protocol' => 'cbc-encrypted-hls'],
                ]]],
            ]],
            'next_href' => 'https://api-v2.soundcloud.com/search/tracks?q=test&limit=20&offset=20',
        ]),
    ]);
    Process::fake();

    $page = (new SoundcloudService)->searchPage('test', 0, 20);

    expect($page['tracks'])->toHaveCount(1)
        ->and($page['tracks'][0]->soundcloud_id)->toBe(21)
        ->and($page['next_offset'])->toBe(20);
    Process::assertNothingRan();
});

it('skips SoundCloud search pages containing only DRM results', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('a', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    $offsets = [];
    Http::fake(function ($request) use (&$offsets) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);
        $offset = (int) ($params['offset'] ?? 0);
        $offsets[] = $offset;

        if ($offset === 0) {
            return Http::response([
                'collection' => [[
                    'id' => 31,
                    'title' => 'DRM Track',
                    'permalink_url' => 'https://soundcloud.com/artist/drm',
                    'duration' => 180000,
                    'streamable' => true,
                    'policy' => 'MONETIZE',
                    'user' => ['id' => 2, 'username' => 'Label'],
                    'media' => ['transcodings' => [[
                        'url' => 'https://api-v2.soundcloud.com/media/drm/stream/cbc-encrypted-hls',
                        'preset' => 'aac_160k',
                        'format' => ['protocol' => 'cbc-encrypted-hls'],
                    ]]],
                ]],
                'next_href' => 'https://api-v2.soundcloud.com/search/tracks?q=test&limit=20&offset=20',
            ]);
        }

        return Http::response([
            'collection' => [[
                'id' => 32,
                'title' => 'Next Playable Track',
                'permalink_url' => 'https://soundcloud.com/artist/next',
                'duration' => 180000,
                'streamable' => true,
                'policy' => 'ALLOW',
                'user' => ['id' => 1, 'username' => 'Artist'],
            ]],
            'next_href' => 'https://api-v2.soundcloud.com/search/tracks?q=test&limit=20&offset=40',
        ]);
    });
    Process::fake();

    $page = (new SoundcloudService)->searchPage('test', 0, 20);

    expect($offsets)->toBe([0, 20])
        ->and($page['tracks'])->toHaveCount(1)
        ->and($page['tracks'][0]->soundcloud_id)->toBe(32)
        ->and($page['next_offset'])->toBe(40);
    Process::assertNothingRan();
});

it('resolves SoundCloud preview streams through the API before falling back to yt-dlp', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('b', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    $url = 'https://soundcloud.com/artist/api-stream-'.uniqid();
    Cache::forget('stream:'.md5($url));
    Http::fake([
        'api-v2.soundcloud.com/resolve*' => Http::response([
            'id' => 100,
            'streamable' => true,
            'policy' => 'MONETIZE',
            'track_authorization' => 'auth-token',
            'media' => ['transcodings' => [
                [
                    'url' => 'https://api-v2.soundcloud.com/media/a/stream/hls',
                    'preset' => 'aac_160k',
                    'format' => ['protocol' => 'hls'],
                ],
                [
                    'url' => 'https://api-v2.soundcloud.com/media/b/stream/cbc-encrypted-hls',
                    'preset' => 'aac_160k',
                    'format' => ['protocol' => 'cbc-encrypted-hls'],
                ],
            ]],
        ]),
        'api-v2.soundcloud.com/media/a/stream/hls*' => Http::response([
            'url' => 'https://playback.example.com/audio.m3u8?signature=ok',
        ]),
    ]);
    Process::fake();

    expect((new SoundcloudService)->streamUrl($url))->toBe('https://playback.example.com/audio.m3u8?signature=ok');
    Process::assertNothingRan();
    Http::assertSent(function ($request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);

        return str_contains($request->url(), '/media/a/stream/hls')
            && ($params['client_id'] ?? null) === str_repeat('b', 32)
            && ($params['track_authorization'] ?? null) === 'auth-token';
    });
});

it('rejects DRM protected SoundCloud preview streams without spawning yt-dlp', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('c', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    $url = 'https://soundcloud.com/artist/drm-stream-'.uniqid();
    Cache::forget('stream:'.md5($url));
    Http::fake([
        'api-v2.soundcloud.com/resolve*' => Http::response([
            'id' => 200,
            'streamable' => true,
            'policy' => 'MONETIZE',
            'media' => ['transcodings' => [[
                'url' => 'https://api-v2.soundcloud.com/media/drm/stream/cbc-encrypted-hls',
                'preset' => 'aac_160k',
                'format' => ['protocol' => 'cbc-encrypted-hls'],
            ]]],
        ]),
    ]);
    Process::fake();

    expect(fn () => (new SoundcloudService)->streamUrl($url))
        ->toThrow(ProtectedMediaException::class);
    Process::assertNothingRan();
    expect((new SoundcloudService)->isTrackBlocked(200))->toBeTrue();
});

it('remembers DRM tracks and filters them from fallback search results', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('f', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    $drmUrl = 'https://soundcloud.com/artist/remembered-drm-'.uniqid();
    Cache::forget('stream:'.md5($drmUrl));
    Http::fake([
        'api-v2.soundcloud.com/resolve*' => Http::response([
            'id' => 311099101,
            'streamable' => true,
            'policy' => 'MONETIZE',
            'media' => ['transcodings' => [[
                'url' => 'https://api-v2.soundcloud.com/media/drm/stream/cbc-encrypted-hls',
                'preset' => 'aac_160k',
                'format' => ['protocol' => 'cbc-encrypted-hls'],
            ]]],
        ]),
    ]);
    Process::fake();

    expect(fn () => (new SoundcloudService)->streamUrl($drmUrl))
        ->toThrow(ProtectedMediaException::class);
    expect((new SoundcloudService)->isTrackBlocked(311099101))->toBeTrue();

    Http::fake(['*' => Http::response('unavailable', 503)]);
    Process::fake(['*' => Process::result(output: json_encode(['entries' => [
        ['id' => 311099101, 'title' => 'DRM track', 'webpage_url' => $drmUrl],
        ['id' => 555, 'title' => 'Playable track', 'webpage_url' => 'https://soundcloud.com/artist/playable'],
    ]]))]);

    $tracks = (new SoundcloudService)->search('query', 0, 20);

    expect($tracks)->toHaveCount(1)
        ->and($tracks[0]->soundcloud_id)->toBe(555)
        ->and($tracks[0]->title)->toBe('Playable track');
});

it('falls back to yt-dlp when SoundCloud preview stream resolution fails', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('d', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    $url = 'https://soundcloud.com/artist/fallback-stream-'.uniqid();
    Cache::forget('stream:'.md5($url));
    Http::fake(['*' => Http::response('unavailable', 503)]);
    Process::fake(['*' => Process::result(output: "https://cdn.example.com/audio.m3u8\n")]);

    expect((new SoundcloudService)->streamUrl($url))->toBe('https://cdn.example.com/audio.m3u8');
    Process::assertRan(fn ($process) => in_array('-g', $process->command, true)
        && in_array($url, $process->command, true));
});

it('falls back to yt-dlp search with a literal query when the SoundCloud API fails', function () {
    config(['services.soundcloud.client_id' => str_repeat('a', 32)]);
    Http::fake(['*' => Http::response('unavailable', 503)]);
    Process::fake(['*' => Process::result(output: '{"entries":[]}')]);
    $query = 'music " $(touch /tmp/should-not-exist)';
    expect((new SoundcloudService)->search($query, 0))->toBe([]);
    Process::assertRan(fn ($process) => is_array($process->command) && in_array('scsearch20:'.$query, $process->command, true));
});

it('scrapes and caches the SoundCloud API client_id', function () {
    config(['services.soundcloud.client_id' => null]);
    Cache::forget('soundcloud:api-client-id');
    Http::fake([
        'https://soundcloud.com/' => Http::response('<script src="https://a-v2.sndcdn.com/assets/app.js"></script>'),
        'https://a-v2.sndcdn.com/assets/app.js' => Http::response('var cfg = {client_id: "12345678901234567890123456789012"};'),
        'api-v2.soundcloud.com/search/tracks*' => Http::response(['collection' => []]),
    ]);
    Process::fake();

    expect((new SoundcloudService)->search('first', 0))->toBe([])
        ->and((new SoundcloudService)->search('second', 0))->toBe([]);
    Http::assertSentCount(4);
    Process::assertNothingRan();
});

it('propagates download process failure', function () {
    Process::fake(['*' => Process::result(errorOutput: 'download failed', exitCode: 1)]);
    expect(fn () => (new TiktokService)->download('https://vm.tiktok.com/ABC/', '/tmp/tiktok-test'))
        ->toThrow(ProcessFailedException::class);
});

it('leaves the installed downloader intact when an update fails', function () {
    Http::fake(['*' => Http::response('unavailable', 503)]);
    $path = storage_path('app/bin/yt-dlp');
    $before = is_file($path) ? hash_file('sha256', $path) : null;
    $this->artisan('ytdlp:update')->assertFailed();
    expect(is_file($path) ? hash_file('sha256', $path) : null)->toBe($before);
});

it('rejects a completed video exceeding the upload limit', function () {
    $directory = sys_get_temp_dir().'/tiktok-'.uniqid();
    mkdir($directory);
    file_put_contents($directory.'/video.mp4', 'oversized');
    config(['ytdlp.max_bytes' => 2]);
    Process::fake();
    try {
        expect(fn () => (new TiktokService)->download('https://vt.tiktok.com/ABC/', $directory))
            ->toThrow(TooLargeFileForDownloadException::class);
    } finally {
        unlink($directory.'/video.mp4');
        rmdir($directory);
    }
});

it('installs only a checksum verified working release', function () {
    $originalStorage = storage_path();
    $temporaryStorage = sys_get_temp_dir().'/ytdlp-update-'.uniqid();
    app()->useStoragePath($temporaryStorage);
    $binary = '#!/usr/bin/env python3';
    Http::fake([
        'api.github.com/*' => Http::response(['tag_name' => '2026.10.21']),
        '*/SHA2-256SUMS' => Http::response(hash('sha256', $binary).'  yt-dlp'),
        '*/yt-dlp' => Http::response($binary),
    ]);
    Process::fake(['*' => Process::result(output: '2026.10.21')]);
    try {
        $this->artisan('ytdlp:update')->assertSuccessful();
        expect(file_get_contents(storage_path('app/bin/yt-dlp')))->toBe($binary);
        Process::assertRan(fn ($process) => str_starts_with($process->command[0], $temporaryStorage.'/app/bin/yt-dlp.')
            && str_ends_with($process->command[0], '.new')
            && $process->command[1] === '--version');
    } finally {
        app()->useStoragePath($originalStorage);
        File::deleteDirectory($temporaryStorage);
    }
});
