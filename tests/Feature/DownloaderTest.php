<?php

use App\Exceptions\TooLargeFileForDownloadException;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use App\Services\YtDlp\Tiktok\TiktokService;
use Illuminate\Process\Exceptions\ProcessFailedException;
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

it('passes search text as a literal argument', function () {
    Process::fake(['*' => Process::result(output: '{"entries":[]}')]);
    $query = 'music " $(touch /tmp/should-not-exist)';
    expect((new SoundcloudService)->search($query, 0))->toBe([]);
    Process::assertRan(fn ($process) => is_array($process->command) && in_array('scsearch20:'.$query, $process->command, true));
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
