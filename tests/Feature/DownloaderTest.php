<?php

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
