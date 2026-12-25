<?php

use App\Jobs\Telegram\Generic\PrepareGenericMediaJob;
use App\Services\Media\MediaUrlValidator;
use App\Services\Telegram\TelegramService;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use App\Services\YtDlp\Utils\Feeder;
use App\Services\YtDlp\Utils\OutputParser;
use App\Services\YtDlp\YtDlpClient;
use App\Services\YtDlp\YtDlpServiceFactory;
use App\Telegram\Middlewares\AuthMiddleware;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

it('passes production yt-dlp tuning flags and isolates cookie copies per process', function () {
    $originalStorage = storage_path();
    $temporaryStorage = sys_get_temp_dir().'/ytdlp-client-'.uniqid();
    app()->useStoragePath($temporaryStorage);
    File::ensureDirectoryExists($temporaryStorage.'/app');
    $cookies = $temporaryStorage.'/cookies.txt';
    file_put_contents($cookies, "# Netscape HTTP Cookie File\n");
    config([
        'ytdlp.cookies_file' => $cookies,
        'ytdlp.remote_components' => 'none',
        'ytdlp.pot_provider_url' => 'http://ytdlp-pot:4416',
        'ytdlp.concurrent_fragments' => 4,
    ]);
    Process::fake(['*' => Process::result(output: 'ok')]);
    $capturedCommand = null;

    try {
        app(YtDlpClient::class)->run(['-J', '--', 'https://example.com/media']);
        Process::assertRan(function ($process) use (&$capturedCommand) {
            $capturedCommand = $process->command;

            return true;
        });
        expect($capturedCommand)->toContain('--ignore-config')
            ->toContain('--cache-dir')
            ->toContain('--no-remote-components')
            ->toContain('--concurrent-fragments')
            ->toContain('--retries')
            ->toContain('--retry-sleep')
            ->toContain('youtubepot-bgutilhttp:base_url=http://ytdlp-pot:4416');
        $cookieIndex = array_search('--cookies', $capturedCommand, true);
        expect($cookieIndex)->not->toBeFalse();
        $cookieCopy = $capturedCommand[$cookieIndex + 1];
        expect($cookieCopy)->not->toBe($cookies)->and(is_file($cookieCopy))->toBeFalse();
    } finally {
        app()->useStoragePath($originalStorage);
        File::deleteDirectory($temporaryStorage);
    }
});

it('auto-detects the managed cookies file when YTDLP_COOKIES_FILE is unset', function () {
    $originalStorage = storage_path();
    $temporaryStorage = sys_get_temp_dir().'/ytdlp-default-cookies-'.uniqid();
    app()->useStoragePath($temporaryStorage);
    File::ensureDirectoryExists($temporaryStorage.'/app');
    file_put_contents($temporaryStorage.'/app/cookies.txt', "# Netscape HTTP Cookie File\n");
    config(['ytdlp.cookies_file' => null]);
    Process::fake(['*' => Process::result(output: 'ok')]);
    $capturedCommand = null;

    try {
        app(YtDlpClient::class)->run(['-J', '--', 'https://example.com/media']);
        Process::assertRan(function ($process) use (&$capturedCommand) {
            $capturedCommand = $process->command;

            return true;
        });
        $cookieIndex = array_search('--cookies', $capturedCommand, true);
        expect($cookieIndex)->not->toBeFalse();
        $cookieCopy = $capturedCommand[$cookieIndex + 1];
        expect($cookieCopy)->toBeString()
            ->and($cookieCopy)->not->toBe($temporaryStorage.'/app/cookies.txt')
            ->and(is_file($cookieCopy))->toBeFalse();
    } finally {
        app()->useStoragePath($originalStorage);
        File::deleteDirectory($temporaryStorage);
    }
});

it('cleans only stale temporary files and preserves fresh media', function () {
    $originalStorage = storage_path();
    $temporaryStorage = sys_get_temp_dir().'/cleanup-'.uniqid();
    app()->useStoragePath($temporaryStorage);
    File::ensureDirectoryExists($temporaryStorage.'/app/tmp');
    File::ensureDirectoryExists($temporaryStorage.'/app/generic/old');
    File::ensureDirectoryExists($temporaryStorage.'/app/generic/new');
    $stale = $temporaryStorage.'/app/tmp/old.mp3';
    $fresh = $temporaryStorage.'/app/tmp/new.mp3';
    $oldDirFile = $temporaryStorage.'/app/generic/old/partial.mp4';
    $newDirFile = $temporaryStorage.'/app/generic/new/partial.mp4';
    file_put_contents($stale, 'old');
    file_put_contents($fresh, 'new');
    file_put_contents($oldDirFile, 'old');
    file_put_contents($newDirFile, 'new');
    touch($stale, now()->subHours(48)->getTimestamp());
    touch($oldDirFile, now()->subHours(48)->getTimestamp());
    touch($temporaryStorage.'/app/generic/old', now()->subHours(48)->getTimestamp());

    try {
        $this->artisan('media:cleanup', ['--hours' => 24])->assertSuccessful();
        expect(is_file($stale))->toBeFalse()
            ->and(is_file($oldDirFile))->toBeFalse()
            ->and(is_file($fresh))->toBeTrue()
            ->and(is_file($newDirFile))->toBeTrue();
    } finally {
        app()->useStoragePath($originalStorage);
        File::deleteDirectory($temporaryStorage);
    }
});

it('deduplicates repeated telegram webhook updates', function () {
    config(['telepath.hook.secret' => 'test-secret', 'telepath.profiles.default.chat_id_fallback' => null]);
    app()->instance(MediaUrlValidator::class, new MediaUrlValidator(fn (): array => ['93.184.216.34']));
    app()->instance(AuthMiddleware::class, new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
    Bus::fake();
    $payload = json_decode(json_encode([
        'update_id' => 500,
        'message' => [
            'message_id' => 1, 'date' => time(),
            'chat' => ['id' => 123, 'type' => 'private'],
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
            'text' => 'https://www.instagram.com/reel/abc123/',
        ],
    ]), true);

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-secret')
        ->postJson('/api/webhook', $payload)->assertOk();
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-secret')
        ->postJson('/api/webhook', $payload)->assertOk();

    Bus::assertDispatchedTimes(PrepareGenericMediaJob::class, 1);
});

it('rejects empty webhook secrets on both webhook endpoints', function () {
    config(['telepath.hook.secret' => null]);
    $this->postJson('/api/webhook', ['update_id' => 1])->assertStatus(503);
    $this->postJson('/telepath/webhook', ['update_id' => 1])->assertStatus(503);
});

it('skips re-downloading an up-to-date yt-dlp release and records status', function () {
    $originalStorage = storage_path();
    $temporaryStorage = sys_get_temp_dir().'/ytdlp-current-'.uniqid();
    app()->useStoragePath($temporaryStorage);
    $managed = $temporaryStorage.'/app/bin/yt-dlp';
    File::ensureDirectoryExists(dirname($managed));
    file_put_contents($managed, 'old-binary');
    chmod($managed, 0750);
    Http::fake(['api.github.com/*' => Http::response(['tag_name' => '2026.10.21'])]);
    Process::fake(['*' => Process::result(output: '2026.10.21')]);

    try {
        $this->artisan('ytdlp:update')->assertSuccessful();
        expect(file_get_contents($managed))->toBe('old-binary');
        Http::assertSentCount(1);
        $status = json_decode((string) file_get_contents($temporaryStorage.'/app/bin/yt-dlp.json'), true);
        expect($status['version'])->toBe('2026.10.21');
    } finally {
        app()->useStoragePath($originalStorage);
        File::deleteDirectory($temporaryStorage);
    }
});

it('rejects a release whose binary reports a different version', function () {
    $originalStorage = storage_path();
    $temporaryStorage = sys_get_temp_dir().'/ytdlp-mismatch-'.uniqid();
    app()->useStoragePath($temporaryStorage);
    $binary = '#!/usr/bin/env python3';
    Http::fake([
        'api.github.com/*' => Http::response(['tag_name' => '2026.10.21']),
        '*/SHA2-256SUMS' => Http::response(hash('sha256', $binary).'  yt-dlp'),
        '*/yt-dlp' => Http::response($binary),
    ]);
    Process::fake(['*' => Process::result(output: '2020.01.01')]);

    try {
        $this->artisan('ytdlp:update')->assertFailed();
        expect(file_exists($temporaryStorage.'/app/bin/yt-dlp'))->toBeFalse();
    } finally {
        app()->useStoragePath($originalStorage);
        File::deleteDirectory($temporaryStorage);
    }
});

it('uses youtube filesize_approx and tolerates missing optional fields', function () {
    $json = json_encode([
        'id' => 'dQw4w9WgXcQ',
        'title' => 'Video title',
        'duration' => 30,
        'formats' => [
            ['format_id' => '140', 'ext' => 'm4a', 'filesize' => null, 'filesize_approx' => 500_000, 'resolution' => 'audio only', 'acodec' => 'mp4a', 'vcodec' => 'none'],
            ['format_id' => '137', 'ext' => 'mp4', 'filesize' => null, 'filesize_approx' => 20_000_000, 'width' => 1920, 'height' => 1080, 'resolution' => '1920x1080', 'vcodec' => 'avc1', 'acodec' => 'none'],
            ['format_id' => '18', 'ext' => 'mp4', 'filesize' => null, 'filesize_approx' => 5_000_000, 'width' => 640, 'height' => 360, 'resolution' => '640x360', 'vcodec' => 'avc1', 'acodec' => 'mp4a'],
        ],
        'thumbnails' => [['url' => 'https://example.com/thumb.jpg', 'width' => 320, 'height' => 180]],
    ]);
    Process::fake(['*' => Process::result(output: $json)]);

    $service = new TelegramService(app(YtDlpServiceFactory::class));
    $data = $service->collectYoutubeMetadata('dQw4w9WgXcQ');

    expect($data->formats)->not->toBeEmpty();
    $video = collect($data->formats)->first(fn ($format) => $format->format_id === '137+140');
    expect($video)->not->toBeNull()
        ->and($video->filesize)->toBe(20_500_000)
        ->and($video->resolution)->toBe('1920x1080');
    $audio = collect($data->formats)->first(fn ($format) => $format->resolution === 'audio only');
    expect($audio)->not->toBeNull()->and($audio->filesize)->toBe(500_000);
});

it('tolerates flat SoundCloud search entries with missing fields', function () {
    config(['services.soundcloud.client_id' => str_repeat('a', 32)]);
    Http::fake(['*' => Http::response('unavailable', 503)]);
    Process::fake(['*' => Process::result(output: json_encode(['entries' => [[
        'id' => 12345,
        'title' => 'Flat Track',
        'webpage_url' => 'https://soundcloud.com/artist/flat-track',
    ]]]))]);
    $tracks = (new SoundcloudService)->search('query', 0, 20);
    expect($tracks)->toHaveCount(1)
        ->and($tracks[0]->soundcloud_id)->toBe(12345)
        ->and($tracks[0]->title)->toBe('Flat Track');
});

it('uses readable YouTube error messages', function () {
    app()->setLocale('ru');
    expect(__('telegram.youtube.handlers.link.error'))->toContain('YouTube')
        ->and(__('telegram.youtube.handlers.link.unavailable'))->toContain('недоступно');
    app()->setLocale('en');
});

it('keeps stdout and stderr progress buffers separate', function () {
    $feeder = new Feeder(new OutputParser);
    $out = $feeder->feed("download:DLJSON:{\"status\":\"downloading\",\"percent\":\" 12%\"}\n", 'out');
    $err = $feeder->feed('[download] warning without newline', 'err');
    $out2 = $feeder->feed("download:DLJSON:{\"status\":\"downloading\",\"percent\":\" 25%\"}\n", 'out');

    expect($out)->toHaveCount(1)
        ->and($out[0]->type)->toBe('download_progress')
        ->and($out[0]->meta['percent_str'])->toBe(' 12%')
        ->and($err)->toBe([])
        ->and($out2)->toHaveCount(1)
        ->and($out2[0]->meta['percent_str'])->toBe(' 25%')
        ->and($feeder->flush('stderr')?->message)->toBe('warning without newline');
});

it('only emits max-sleep-interval when sleep-interval is configured', function () {
    config(['ytdlp.sleep_interval' => null, 'ytdlp.max_sleep_interval' => 5]);
    $captured = null;
    Process::fake(function ($process) use (&$captured) {
        $captured = $process->command;

        return Process::result(output: 'ok');
    });
    app(YtDlpClient::class)->run(['--', 'https://example.com/a']);
    expect($captured)->not->toContain('--max-sleep-interval');

    config(['ytdlp.sleep_interval' => 1, 'ytdlp.max_sleep_interval' => 5]);
    $captured = null;
    Process::fake(function ($process) use (&$captured) {
        $captured = $process->command;

        return Process::result(output: 'ok');
    });
    app(YtDlpClient::class)->run(['--', 'https://example.com/b']);
    expect($captured)->toContain('--sleep-interval')->toContain('--max-sleep-interval');
});
