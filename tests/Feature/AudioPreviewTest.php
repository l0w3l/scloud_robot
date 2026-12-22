<?php

use App\Http\Middleware\VerifyTelegramWebhook;
use App\Services\FFMpeg\FFMpegService;
use App\Services\FFMpeg\FFMpegServiceInterface;
use Illuminate\Http\Request;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

it('rejects invalid and foreign preview URLs without starting processes', function () {
    Process::fake();
    foreach (['https://127.0.0.1/private', 'file:///etc/passwd', 'https://soundcloud.com.evil.test/a/b'] as $url) {
        $this->get('/soundcloud/stream/'.base64_encode($url).'.mp3')->assertNotFound();
    }
    Process::assertNothingRan();
});

it('serves cached previews with matching GET and HEAD headers and byte ranges', function () {
    $url = 'https://soundcloud.com/test/preview-'.uniqid();
    $path = FFMpegService::fragmentPath($url);
    File::ensureDirectoryExists(dirname($path));
    file_put_contents($path, str_repeat('mp3', 100));
    Process::fake();
    $route = '/soundcloud/stream/'.base64_encode($url).'.mp3';
    try {
        $this->get($route)->assertOk()->assertHeader('Content-Type', 'audio/mpeg')->assertHeader('Content-Length', '300');
        $this->head($route)->assertOk()->assertHeader('Content-Length', '300');
        $this->withHeader('Range', 'bytes=0-9')->get($route)->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-9/300');
        Process::assertNothingRan();
    } finally {
        File::delete($path);
    }
});

it('returns a retryable response when preview generation fails', function () {
    config(['services.soundcloud.client_id' => str_repeat('a', 32)]);
    $url = 'https://soundcloud.com/test/failing-preview-'.uniqid();
    Cache::forget('stream:'.md5($url));
    $service = Mockery::mock(FFMpegServiceInterface::class);
    $service->shouldReceive('getFragmentPath')->once()->andThrow(new RuntimeException('source unavailable'));
    app()->instance(FFMpegServiceInterface::class, $service);
    Http::fake(['*' => Http::response('unavailable', 503)]);
    Process::fake(['*' => Process::result(output: 'https://cdn.example.com/audio')]);
    $route = '/soundcloud/stream/'.base64_encode($url).'.mp3';
    $this->get($route)->assertStatus(503)->assertHeader('Retry-After', '5');
});

it('returns a terminal response for DRM protected previews', function () {
    config(['services.soundcloud.client_id' => str_repeat('a', 32)]);
    $url = 'https://soundcloud.com/test/drm-preview-'.uniqid();
    Cache::forget('stream:'.md5($url));
    Http::fake([
        'api-v2.soundcloud.com/resolve*' => Http::response([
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

    $response = $this->get('/soundcloud/stream/'.base64_encode($url).'.mp3');
    $response->assertNotFound();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    Process::assertNothingRan();
});

it('rejects forged Telegram webhook requests', function () {
    config(['telepath.hook.secret' => 'test-secret']);
    $this->postJson('/api/webhook', ['update_id' => 1])->assertForbidden();
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'wrong')->postJson('/api/webhook', [])->assertForbidden();
});

it('never publishes partial audio when FFmpeg fails', function () {
    $url = 'https://soundcloud.com/test/atomic-'.uniqid();
    $path = FFMpegService::fragmentPath($url);
    Process::fake(function ($process) {
        file_put_contents(end($process->command), 'partial audio');

        return Process::result(errorOutput: 'conversion failed', exitCode: 1);
    });
    expect(fn () => (new FFMpegService)->getFragmentPath($url, 'https://cdn.example.com/audio'))
        ->toThrow(ProcessFailedException::class);
    expect(is_file($path))->toBeFalse()->and(glob($path.'.*.tmp'))->toBe([]);
});

it('allows webhook requests with the configured secret', function () {
    config(['telepath.hook.secret' => 'test-secret']);
    $request = Request::create('/api/webhook', 'POST');
    $request->headers->set('X-Telegram-Bot-Api-Secret-Token', 'test-secret');
    $response = (new VerifyTelegramWebhook)->handle($request, fn () => response('accepted'));
    expect($response->getContent())->toBe('accepted');
});

it('generates a thirty second preview by default', function () {
    $url = 'https://soundcloud.com/test/thirty-'.uniqid();
    $path = FFMpegService::fragmentPath($url);
    Process::fake(function ($process) {
        $command = $process->command;
        expect($command[array_search('-t', $command, true) + 1])->toBe('30');
        file_put_contents(end($command), 'complete MP3');

        return Process::result();
    });
    try {
        expect((new FFMpegService)->getFragmentPath($url, 'https://cdn.example.com/audio'))->toBe($path);
        expect(file_get_contents($path))->toBe('complete MP3');
    } finally {
        File::delete($path);
    }
});

it('embeds the cover into generated preview audio', function () {
    $url = 'https://soundcloud.com/test/cover-'.uniqid();
    $path = FFMpegService::fragmentPath($url);
    $cover = tempnam(sys_get_temp_dir(), 'cover-');
    file_put_contents($cover, 'jpeg');
    Process::fake(function ($process) use ($cover) {
        $command = $process->command;
        expect($command)->toContain($cover)
            ->and($command)->toContain('attached_pic')
            ->and(end($command))->not->toBe($cover);
        file_put_contents(end($command), 'complete MP3');

        return Process::result();
    });
    try {
        expect((new FFMpegService)->getFragmentPath($url, 'https://cdn.example.com/audio', 30, $cover))->toBe($path);
        expect(file_get_contents($path))->toBe('complete MP3');
    } finally {
        File::delete($path);
        @unlink($cover);
    }
});
