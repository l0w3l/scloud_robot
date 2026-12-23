<?php

use App\Data\YtDlp\Generic\GenericFormatData;
use App\Data\YtDlp\Generic\GenericMediaData;
use App\Exceptions\Services\Media\UnsupportedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Jobs\Telegram\Generic\DownloadGenericInlineJob;
use App\Jobs\Telegram\Generic\DownloadGenericMediaJob;
use App\Jobs\Telegram\Generic\PrepareGenericMediaJob;
use App\Jobs\Telegram\Soundcloud\UploadSoundcloudPlaylistJob;
use App\Jobs\Telegram\Youtube\PullMetadataJob;
use App\Models\GenericMedia;
use App\Models\GenericMediaFormat;
use App\Services\Media\MediaUrlValidator;
use App\Services\Telegram\GenericInlineService;
use App\Services\Telegram\TelegramService;
use App\Services\YtDlp\Generic\GenericMediaService;
use App\Services\YtDlp\YtDlpClient;
use App\Services\YtDlp\YtDlpServiceFactory;
use App\Telegram\Keyboards\Inline\Generic\Buttons\DownloadGenericFormatButton;
use App\Telegram\Keyboards\Inline\Generic\GenericMediaKeyboardFactory;
use App\Telegram\Middlewares\AuthMiddleware;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Lowel\Telepath\Core\Router\TelegramDispatcher;
use Lowel\Telepath\Facades\SpiritBox;
use Lowel\Telepath\Helpers\Hasher;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\TransportInterface;
use Phptg\BotApi\Type\Update\Update;

uses(RefreshDatabase::class);

function publicUrlValidator(): MediaUrlValidator
{
    return new MediaUrlValidator(fn (string $host): array => ['93.184.216.34']);
}

function genericInfoFixture(array $overrides = []): array
{
    return array_replace([
        'id' => 'abc123',
        'extractor_key' => 'Instagram',
        'title' => 'Reel from Instagram',
        'uploader' => 'creator',
        'duration' => 42.5,
        'thumbnail' => 'https://example.com/thumb.jpg',
        'webpage_url' => 'https://www.instagram.com/reel/abc123/',
        'formats' => [
            ['format_id' => '140', 'ext' => 'm4a', 'vcodec' => 'none', 'acodec' => 'mp4a.40.2', 'filesize' => 1_000_000],
            ['format_id' => '18', 'ext' => 'mp4', 'vcodec' => 'avc1', 'acodec' => 'mp4a', 'width' => 640, 'height' => 360, 'filesize' => 5_000_000],
            ['format_id' => '136', 'ext' => 'mp4', 'vcodec' => 'avc1', 'acodec' => 'none', 'width' => 1280, 'height' => 720, 'filesize' => 10_000_000],
            ['format_id' => '137', 'ext' => 'mp4', 'vcodec' => 'avc1', 'acodec' => 'none', 'width' => 1920, 'height' => 1080, 'filesize' => 20_000_000],
            ['format_id' => '401', 'ext' => 'mp4', 'vcodec' => 'av01', 'acodec' => 'none', 'width' => 3840, 'height' => 2160, 'filesize' => 80_000_000],
            ['format_id' => 'sb0', 'ext' => 'mhtml', 'vcodec' => 'none', 'acodec' => 'none', 'format_note' => 'storyboard'],
        ],
    ], $overrides);
}

it('validates media urls and blocks local or private targets', function () {
    $validator = publicUrlValidator();

    expect($validator->extractFromText('Смотри https://www.instagram.com/reel/abc123/.'))
        ->toBe('https://www.instagram.com/reel/abc123/')
        ->and($validator->isSafe('https://example.com/video'))->toBeTrue()
        ->and($validator->isSafe('http://127.0.0.1/internal'))->toBeFalse()
        ->and($validator->isSafe('http://localhost/internal'))->toBeFalse()
        ->and($validator->isSafe('http://169.254.169.254/latest/meta-data'))->toBeFalse()
        ->and($validator->isSafe('https://example.com:8443/video'))->toBeFalse()
        ->and($validator->isSafe('file:///etc/passwd'))->toBeFalse()
        ->and($validator->isSafe('http://100.100.100.200/latest/meta-data'))->toBeFalse()
        ->and($validator->isSafe('http://100.64.0.1/'))->toBeFalse()
        ->and($validator->isSafe('http://192.0.2.1/'))->toBeFalse()
        ->and($validator->isSafe('http://198.18.0.1/'))->toBeFalse()
        ->and($validator->isSafe('http://[::1]/'))->toBeFalse()
        ->and($validator->isSafe('http://[fc00::1]/'))->toBeFalse()
        ->and($validator->isSafe('http://[fe80::1]/'))->toBeFalse()
        ->and($validator->isSafe('http://[::ffff:127.0.0.1]/'))->toBeFalse()
        ->and((new MediaUrlValidator(fn (): array => ['10.0.0.5']))->isSafe('https://internal.example.com/x'))->toBeFalse();
});

it('can skip synchronous dns checks for fast webhook routing', function () {
    $called = false;
    $validator = new MediaUrlValidator(function () use (&$called): array {
        $called = true;

        return ['93.184.216.34'];
    });

    expect($validator->extractFromText('https://example.com/video', false))->toBe('https://example.com/video')
        ->and($called)->toBeFalse();
});

it('extracts instagram metadata and builds size limited format options', function () {
    $validator = publicUrlValidator();
    $url = 'https://www.instagram.com/reel/abc123/';
    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture()))]);

    $service = new GenericMediaService(app(YtDlpClient::class), $validator);
    $media = $service->extract($url);

    expect($media->title)->toBe('Reel from Instagram')
        ->and($media->extractor)->toBe('Instagram')
        ->and($media->duration)->toBe(42)
        ->and($media->formats)->toHaveCount(4);

    $videoFormats = array_values(array_filter($media->formats, fn (GenericFormatData $format) => $format->kind === 'video'));
    expect(array_map(fn (GenericFormatData $format) => $format->height, $videoFormats))->toBe([1080, 720, 360])
        ->and($videoFormats[0]->selector)->toBe('137+140')
        ->and($videoFormats[0]->filesize)->toBe(21_000_000)
        ->and($media->formats[array_key_last($media->formats)]->kind)->toBe('audio')
        ->and($media->formats[array_key_last($media->formats)]->selector)->toBe('bestaudio/best');

    expect($service->chooseFormat($media, 'video')->height)->toBe(1080)
        ->and($service->chooseFormat($media, 'audio')->kind)->toBe('audio');

    Process::assertRan(fn ($process) => in_array('--ignore-config', $process->command, true)
        && in_array('--no-remote-components', $process->command, true)
        && in_array('--no-playlist', $process->command, true)
        && in_array('-J', $process->command, true)
        && in_array($url, $process->command, true));
});

it('rejects unsupported media metadata failures', function () {
    Process::fake(['*' => Process::result(errorOutput: 'ERROR: Unsupported URL', exitCode: 1)]);
    $service = new GenericMediaService(app(YtDlpClient::class), publicUrlValidator());

    expect(fn () => $service->extract('https://example.com/unsupported'))
        ->toThrow(UnsupportedMediaException::class, 'ERROR: Unsupported URL');
});

it('classifies codecs correctly, rejects live streams and oversized-only lists', function () {
    $service = new GenericMediaService(app(YtDlpClient::class), publicUrlValidator());
    $url = 'https://example.com/media';
    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture([
        'formats' => [
            ['format_id' => 'audio-mp4', 'ext' => 'mp4', 'vcodec' => 'none', 'acodec' => 'mp4a', 'filesize' => 1_000_000],
        ],
    ])))]);
    $audioOnly = $service->extract($url);
    expect($audioOnly->formats)->toHaveCount(1)
        ->and($audioOnly->formats[0]->kind)->toBe('audio')
        ->and($service->chooseFormat($audioOnly, 'video')->kind)->toBe('audio');

    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture([
        'formats' => [
            ['format_id' => 'aud', 'ext' => 'm4a', 'vcodec' => 'none', 'acodec' => 'mp4a', 'filesize' => 1_000_000],
            ['format_id' => 'vid', 'ext' => 'mp4', 'vcodec' => 'avc1', 'acodec' => null, 'width' => 1280, 'height' => 720, 'filesize' => 5_000_000],
        ],
    ], ['id' => 'other'])))]);
    $combined = $service->extract('https://example.com/combined');
    expect($combined->formats[0]->selector)->toBe('vid+aud');

    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture([
        'id' => 'live',
        'live_status' => 'is_live',
    ])))]);
    expect(fn () => $service->extract('https://example.com/live'))->toThrow(UnsupportedMediaException::class, 'Live streams');

    config(['ytdlp.max_bytes' => 2_000_000]);
    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture([
        'id' => 'big',
        'formats' => [
            ['format_id' => 'a', 'ext' => 'm4a', 'vcodec' => 'none', 'acodec' => 'mp4a', 'filesize' => 5_000_000],
            ['format_id' => 'v', 'ext' => 'mp4', 'vcodec' => 'avc1', 'acodec' => 'none', 'height' => 1080, 'filesize' => 5_000_000],
        ],
    ])))]);
    expect(fn () => $service->extract('https://example.com/big'))->toThrow(TooLargeFileForDownloadException::class);
});

it('shows a busy status instead of hanging when another download holds the lock', function () {
    $service = new GenericMediaService(app(YtDlpClient::class), publicUrlValidator());
    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture()))]);
    $media = $service->persist($service->extract('https://www.instagram.com/reel/abc123/'));
    $format = $media->formats()->where('kind', 'video')->firstOrFail();

    $lock = Cache::lock('generic:download:'.$format->id, 60);
    expect($lock->get())->toBeTrue();
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->once()->withArgs(function ($endpoint, $body) {
        expect($endpoint)->toEndWith('/editMessageText')
            ->and(json_decode($body, true)['text'])->toBe(__('telegram.common.busy'));

        return true;
    })->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));

    try {
        (new DownloadGenericMediaJob(genericCallbackUpdate(), $format))->handle();
    } finally {
        $lock->release();
    }
});

it('persists generic media and preserves cached telegram file ids', function () {
    $service = new GenericMediaService(app(YtDlpClient::class), publicUrlValidator());
    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture()))]);
    $metadata = $service->extract('https://www.instagram.com/reel/abc123/');

    $media = $service->persist($metadata);
    $format = $media->formats()->where('kind', 'video')->orderByDesc('height')->first();
    expect($format)->not->toBeNull();
    $format->update(['file_id' => 'cached-video-id']);

    $service->persist($metadata);
    $fresh = GenericMedia::with('formats')->where('url_hash', hash('sha256', $metadata->sourceUrl))->firstOrFail();
    expect($fresh->formats()->where('kind', 'video')->orderByDesc('height')->first()->file_id)->toBe('cached-video-id');
    expect($service->cachedFormat($metadata->sourceUrl, 'video')?->file_id)->toBe('cached-video-id');
});

it('downloads a selected format into an isolated directory and enforces size', function () {
    $service = new GenericMediaService(app(YtDlpClient::class), publicUrlValidator());
    $media = new GenericMediaData(
        sourceUrl: 'https://www.instagram.com/reel/abc123/',
        webpageUrl: 'https://www.instagram.com/reel/abc123/',
        extractor: 'Instagram',
        mediaId: 'abc123',
        title: 'Reel',
        uploader: null,
        duration: 10,
        thumbnail: null,
        isLive: false,
        formats: [new GenericFormatData('video', '720p', '136+140', 10_000_000, 1280, 720, 'mp4')],
    );
    $directory = sys_get_temp_dir().'/generic-download-'.uniqid();
    Process::fake(function ($process) use ($directory) {
        file_put_contents($directory.'/media.mp4', 'video-bytes');

        return Process::result();
    });

    try {
        $downloaded = $service->download($media, $media->formats[0], $directory);
        expect($downloaded->kind)->toBe('video')
            ->and($downloaded->ext)->toBe('mp4')
            ->and($downloaded->filesize)->toBe(strlen('video-bytes'));
        Process::assertRan(fn ($process) => in_array('--merge-output-format', $process->command, true)
            && in_array('136+140', $process->command, true));
    } finally {
        File::deleteDirectory($directory);
    }

    $directory = sys_get_temp_dir().'/generic-download-'.uniqid();
    Process::fake(function ($process) use ($directory) {
        file_put_contents($directory.'/media.mp4', 'toolarge');

        return Process::result();
    });
    config(['ytdlp.max_bytes' => 3]);

    try {
        expect(fn () => $service->download($media, $media->formats[0], $directory))
            ->toThrow(TooLargeFileForDownloadException::class);
    } finally {
        File::deleteDirectory($directory);
    }
});

function genericCallbackUpdate(): Update
{
    return Update::fromJson(json_encode([
        'update_id' => 350,
        'callback_query' => [
            'id' => 'callback-1',
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
            'message' => [
                'message_id' => 77, 'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
                'text' => 'Choose a format',
            ],
            'chat_instance' => 'instance',
            'data' => 'button-data',
        ],
    ]));
}

it('downloads and uploads a selected generic format, then reuses its file_id', function () {
    $service = new GenericMediaService(app(YtDlpClient::class), publicUrlValidator());
    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture()))]);
    $metadata = $service->extract('https://www.instagram.com/reel/abc123/');
    $media = $service->persist($metadata);
    $format = $media->formats()->where('kind', 'video')->orderByDesc('height')->firstOrFail();

    Process::fake(function ($process) {
        $command = $process->command;
        $directory = $command[array_search('-P', $command, true) + 1];
        file_put_contents($directory.'/media.mp4', 'downloaded-video');

        return Process::result();
    });
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->twice()->andReturnUsing(function ($endpoint, $body) {
        if (str_ends_with($endpoint, '/sendVideo') || str_ends_with($endpoint, '/editMessageText')) {
            if (str_ends_with($endpoint, '/sendVideo')) {
                expect(json_decode($body, true)['video'])->toBe('cached-video');
            }

            return new ApiResponse(200, json_encode(['ok' => true, 'result' => [
                'message_id' => 2, 'date' => time(), 'chat' => ['id' => 123, 'type' => 'private'],
                'video' => ['file_id' => 'uploaded-video', 'file_unique_id' => 'u', 'width' => 1920, 'height' => 1080, 'duration' => 42],
            ]]));
        }

        return new ApiResponse(200, '{"ok":true,"result":true}');
    });
    $transport->shouldReceive('postWithFiles')->once()->withArgs(function ($endpoint, $data, $files) {
        expect($endpoint)->toEndWith('/sendVideo');
        expect(file_get_contents(array_values($files)[0]->pathOrResource))->toBe('downloaded-video');

        return true;
    })->andReturn(new ApiResponse(200, json_encode(['ok' => true, 'result' => [
        'message_id' => 2, 'date' => time(), 'chat' => ['id' => 123, 'type' => 'private'],
        'video' => ['file_id' => 'uploaded-video', 'file_unique_id' => 'u', 'width' => 1920, 'height' => 1080, 'duration' => 42],
    ]])));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    app()->instance(MediaUrlValidator::class, publicUrlValidator());

    $job = new DownloadGenericMediaJob(genericCallbackUpdate(), $format);
    $job->handle();
    expect($format->fresh()->file_id)->toBe('uploaded-video');

    // Second call reuses the cached Telegram file_id without starting yt-dlp.
    $processCount = 0;
    Process::fake(function ($process) use (&$processCount) {
        $processCount++;

        return Process::result();
    });
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->twice()->andReturnUsing(function ($endpoint, $body) {
        if (str_ends_with($endpoint, '/sendVideo')) {
            expect(json_decode($body, true)['video'])->toBe('uploaded-video');
        }

        return new ApiResponse(200, str_ends_with($endpoint, '/deleteMessage')
            ? '{"ok":true,"result":true}'
            : json_encode(['ok' => true, 'result' => [
                'message_id' => 2, 'date' => time(), 'chat' => ['id' => 123, 'type' => 'private'],
                'video' => ['file_id' => 'uploaded-video', 'file_unique_id' => 'u', 'width' => 1920, 'height' => 1080, 'duration' => 42],
            ]]));
    });
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    (new DownloadGenericMediaJob(genericCallbackUpdate(), $format->fresh()))->handle();
    expect($processCount)->toBe(0);
});

it('uploads a chosen generic inline mode to storage chat and replaces inline media', function () {
    config(['services.telegram.storage_chat_id' => -100777, 'telepath.profiles.default.chat_id_fallback' => null]);
    $url = 'https://www.instagram.com/reel/abc123/';
    app()->instance(MediaUrlValidator::class, publicUrlValidator());
    Process::fake(function ($process) {
        $command = $process->command;
        if (in_array('-J', $command, true)) {
            return Process::result(output: json_encode(genericInfoFixture()));
        }
        $directory = $command[array_search('-P', $command, true) + 1];
        file_put_contents($directory.'/media.mp3', 'audio-bytes');

        return Process::result();
    });

    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->times(3)->andReturnUsing(function ($endpoint, $body) {
        if (str_ends_with($endpoint, '/editMessageMedia')) {
            $data = json_decode($body, true);
            expect($data['inline_message_id'])->toBe('inline-generic')
                ->and($data['media']['type'])->toBe('audio')
                ->and($data['media']['media'])->toBe('uploaded-audio');

            return new ApiResponse(200, '{"ok":true,"result":true}');
        }

        return new ApiResponse(200, '{"ok":true,"result":true}');
    });
    $transport->shouldReceive('postWithFiles')->once()->withArgs(function ($endpoint, $data, $files) {
        expect($endpoint)->toEndWith('/sendAudio')
            ->and((string) $data['chat_id'])->toBe('-100777')
            ->and(file_get_contents(array_values($files)[0]->pathOrResource))->toBe('audio-bytes');

        return true;
    })->andReturn(new ApiResponse(200, json_encode(['ok' => true, 'result' => [
        'message_id' => 4, 'date' => time(), 'chat' => ['id' => -100777, 'type' => 'channel'],
        'audio' => ['file_id' => 'uploaded-audio', 'file_unique_id' => 'u', 'duration' => 42],
    ]])));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    $update = Update::fromJson(json_encode([
        'update_id' => 360,
        'chosen_inline_result' => [
            'result_id' => GenericInlineService::resultId($url, 'audio'),
            'inline_message_id' => 'inline-generic',
            'query' => $url,
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
        ],
    ]));

    (new DownloadGenericInlineJob($update, $url, 'audio'))->handle();

    $format = GenericMediaFormat::query()
        ->whereHas('media', fn ($query) => $query->where('url_hash', hash('sha256', $url)))
        ->where('kind', 'audio')
        ->first();
    expect($format?->file_id)->toBe('uploaded-audio');
});

it('generates download buttons and dispatches only one generic job per update', function () {
    $validator = publicUrlValidator();
    app()->instance(MediaUrlValidator::class, $validator);
    Process::fake(['*' => Process::result(output: json_encode(genericInfoFixture()))]);
    $service = app(GenericMediaService::class);
    $media = $service->persist($service->extract('https://www.instagram.com/reel/abc123/'));

    $keyboard = app(GenericMediaKeyboardFactory::class)->formatKeyboard($media);
    $rows = $keyboard->toRequestArray()['inline_keyboard'];
    expect($rows)->toHaveCount(5)
        ->and($rows[0][0]['callback_data'])->toStartWith(Hasher::shortHash(DownloadGenericFormatButton::class).':');

    Bus::fake();
    app()->instance(AuthMiddleware::class, new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
    $update = Update::fromJson(json_encode([
        'update_id' => 301,
        'message' => [
            'message_id' => 1, 'date' => time(),
            'chat' => ['id' => 123, 'type' => 'private'],
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
            'text' => 'look https://www.instagram.com/reel/abc123/',
        ],
    ]));
    app(TelegramDispatcher::class)->dispatch($update);
    Bus::assertDispatched(PrepareGenericMediaJob::class, fn ($job) => $job->url === 'https://www.instagram.com/reel/abc123/' && $job->queue === 'downloads');
});

it('answers generic inline links with cached or downloadable results and queues selected mode', function () {
    config(['services.telegram.storage_chat_id' => -100777, 'telepath.profiles.default.chat_id_fallback' => null]);
    $url = 'https://www.instagram.com/reel/abc123/';
    app()->instance(MediaUrlValidator::class, publicUrlValidator());
    app()->instance(AuthMiddleware::class, new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
    Process::fake();

    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->once()->withArgs(function ($endpoint, $body) use ($url) {
        $results = json_decode($body, true)['results'];
        expect($endpoint)->toEndWith('/answerInlineQuery')
            ->and($results)->toHaveCount(2)
            ->and($results[0]['id'])->toBe(GenericInlineService::resultId($url, 'video'))
            ->and($results[1]['id'])->toBe(GenericInlineService::resultId($url, 'audio'))
            ->and($results[0]['reply_markup']['inline_keyboard'][0][0]['url'])->toBe($url);

        return true;
    })->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));

    $update = Update::fromJson(json_encode([
        'update_id' => 302,
        'inline_query' => [
            'id' => 'query-generic', 'offset' => '', 'query' => $url,
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
        ],
    ]));
    app(TelegramDispatcher::class)->dispatch($update);
    Process::assertNothingRan();

    Bus::fake();
    $chosen = Update::fromJson(json_encode([
        'update_id' => 303,
        'chosen_inline_result' => [
            'result_id' => GenericInlineService::resultId($url, 'audio'),
            'inline_message_id' => 'inline-generic',
            'query' => $url,
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
        ],
    ]));
    app(TelegramDispatcher::class)->dispatch($chosen);
    Bus::assertDispatched(DownloadGenericInlineJob::class, fn ($job) => $job->url === $url && $job->mode === 'audio' && $job->queue === 'downloads');

    Bus::fake();
    $forged = Update::fromJson(json_encode([
        'update_id' => 304,
        'chosen_inline_result' => [
            'result_id' => 'generic_video_'.str_repeat('a', 40),
            'inline_message_id' => 'inline-generic',
            'query' => $url,
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
        ],
    ]));
    app(TelegramDispatcher::class)->dispatch($forged);
    Bus::assertNotDispatched(DownloadGenericInlineJob::class);
});

it('resolves YouTube live and trailing slash links and falls back to generic for shadowed URLs', function () {
    $telegramService = new TelegramService(app(YtDlpServiceFactory::class));
    expect($telegramService->resolveYoutubeLink('https://www.youtube.com/live/dQw4w9WgXcQ'))->toBe('dQw4w9WgXcQ')
        ->and($telegramService->resolveYoutubeLink('https://www.youtube.com/shorts/dQw4w9WgXcQ/'))->toBe('dQw4w9WgXcQ')
        ->and($telegramService->resolveSoundcloudLink('https://soundcloud.com/artist/sets/name'))->toBeNull()
        ->and($telegramService->resolveSoundcloudLink('https://soundcloud.com/artist/track/'))->toBe('https://soundcloud.com/artist/track');

    config(['telepath.profiles.default.chat_id_fallback' => null]);
    app()->instance(MediaUrlValidator::class, publicUrlValidator());
    app()->instance(AuthMiddleware::class, new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
    foreach ([
        ['message' => 'https://www.youtube.com/playlist?list=PL123', 'job' => PrepareGenericMediaJob::class],
        ['message' => 'https://soundcloud.com/artist/sets/name', 'job' => UploadSoundcloudPlaylistJob::class, 'type' => 'playlist'],
        ['message' => 'https://soundcloud.com/artist', 'job' => UploadSoundcloudPlaylistJob::class, 'type' => 'profile'],
        ['message' => 'https://www.youtube.com/live/dQw4w9WgXcQ', 'job' => PullMetadataJob::class],
    ] as $index => $case) {
        Bus::fake();
        $update = Update::fromJson(json_encode([
            'update_id' => 400 + $index,
            'message' => [
                'message_id' => 1, 'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
                'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
                'text' => $case['message'],
            ],
        ]));
        app(TelegramDispatcher::class)->dispatch($update);
        Bus::assertDispatched($case['job']);
        if (isset($case['type'])) {
            Bus::assertDispatched(
                UploadSoundcloudPlaylistJob::class,
                fn (UploadSoundcloudPlaylistJob $job) => $job->type === $case['type'],
            );
        }
    }
});
