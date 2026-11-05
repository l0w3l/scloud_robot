<?php

use App\Jobs\Telegram\Tiktok\UploadTiktokJob;
use App\Services\Telegram\TelegramServiceInterface;
use App\Services\Telegram\TiktokInlineService;
use App\Services\YtDlp\Tiktok\TiktokService;
use App\Telegram\Middlewares\AuthMiddleware;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Lowel\Telepath\Core\Router\TelegramDispatcher;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\TransportInterface;
use Phptg\BotApi\Type\Update\Update;

function tiktokInlineUpdate(string $url, bool $chosen = false, ?string $resultId = null): Update
{
    $user = ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'];

    return Update::fromJson(json_encode([
        'update_id' => 60,
        $chosen ? 'chosen_inline_result' : 'inline_query' => $chosen
            ? ['result_id' => $resultId ?? TiktokInlineService::resultId($url), 'inline_message_id' => 'inline-tiktok', 'query' => $url, 'from' => $user]
            : ['id' => 'query-60', 'offset' => '', 'query' => $url, 'from' => $user],
    ]));
}

beforeEach(function () {
    config(['services.telegram.storage_chat_id' => -100777, 'telepath.profiles.default.chat_id_fallback' => null]);
    app()->instance(AuthMiddleware::class, new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
});

it('answers TikTok inline links without searching SoundCloud or downloading', function (string $url) {
    Process::fake();
    $service = Mockery::mock(TelegramServiceInterface::class);
    $service->shouldNotReceive('resolveSoundcloudLink', 'smartSoundcloudSearch');
    app()->instance(TelegramServiceInterface::class, $service);
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->once()->withArgs(function ($endpoint, $body) use ($url) {
        $result = json_decode($body, true)['results'][0];
        expect($endpoint)->toEndWith('/answerInlineQuery');
        expect($result['type'])->toBe('article')->and(strlen($result['id']))->toBeLessThanOrEqual(64);
        expect($result['reply_markup']['inline_keyboard'][0][0]['url'])->toBe($url);

        return true;
    })->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    app(TelegramDispatcher::class)->dispatch(tiktokInlineUpdate($url));
    Process::assertNothingRan();
})->with(['https://vm.tiktok.com/ABC/', 'https://www.tiktok.com/@user/video/123']);

it('serves a cached TikTok as a ready inline video', function () {
    $url = 'https://vt.tiktok.com/cached/';
    Cache::put(TiktokInlineService::cacheKey($url), 'cached-video', 3600);
    $result = (new TiktokInlineService)->result($url)->toRequestArray();
    expect($result['type'])->toBe('video')->and($result['video_file_id'])->toBe('cached-video');
});

it('queues the selected TikTok link using Telepath routing', function () {
    Bus::fake();
    $url = 'https://vm.tiktok.com/chosen/';
    app(TelegramDispatcher::class)->dispatch(tiktokInlineUpdate($url, true));
    Bus::assertDispatched(UploadTiktokJob::class, fn ($job) => $job->url === $url && $job->queue === 'downloads');
});

it('rejects a chosen result whose id does not match its link', function () {
    Bus::fake();
    app(TelegramDispatcher::class)->dispatch(tiktokInlineUpdate('https://vm.tiktok.com/chosen/', true, TiktokInlineService::resultId('https://vm.tiktok.com/different/')));
    Bus::assertNothingDispatched();
});

it('uploads to the storage chat then replaces the inline text with a video', function () {
    $url = 'https://vm.tiktok.com/upload/';
    $service = Mockery::mock(TiktokService::class);
    $directory = null;
    $service->shouldReceive('download')->once()->andReturnUsing(function ($link, $path) use (&$directory) {
        $directory = $path;
        file_put_contents($path.'/video.mp4', 'video');

        return $path.'/video.mp4';
    });
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('postWithFiles')->once()->withArgs(function ($endpoint, $data, $files) {
        expect($endpoint)->toEndWith('/sendVideo');
        expect((string) $data['chat_id'])->toBe('-100777');
        expect(file_get_contents(array_values($files)[0]->pathOrResource))->toBe('video');

        return true;
    })->andReturn(new ApiResponse(200, json_encode(['ok' => true, 'result' => [
        'message_id' => 1, 'date' => time(), 'chat' => ['id' => -100777, 'type' => 'channel'],
        'video' => ['file_id' => 'uploaded-video', 'file_unique_id' => 'unique', 'width' => 720, 'height' => 1280, 'duration' => 30],
    ]])));
    $transport->shouldReceive('post')->once()->withArgs(function ($endpoint, $body) {
        $data = json_decode($body, true);
        expect($endpoint)->toEndWith('/editMessageMedia');
        expect($data['inline_message_id'])->toBe('inline-tiktok');
        expect($data['media']['media'])->toBe('uploaded-video');

        return true;
    })->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    (new UploadTiktokJob(tiktokInlineUpdate($url, true), $url))->handle($service);
    expect(Cache::get(TiktokInlineService::cacheKey($url)))->toBe('uploaded-video');
    expect(is_dir($directory))->toBeFalse();
});

it('reuses an upload cached between inline search and selection', function () {
    $url = 'https://vm.tiktok.com/reuse/';
    Cache::put(TiktokInlineService::cacheKey($url), 'cached-video', 3600);
    $service = Mockery::mock(TiktokService::class);
    $service->shouldNotReceive('download');
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->once()->withArgs(fn ($endpoint) => str_ends_with($endpoint, '/editMessageMedia'))
        ->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    (new UploadTiktokJob(tiktokInlineUpdate($url, true), $url))->handle($service);
});

it('replaces the inline placeholder with an error when downloading fails', function () {
    $url = 'https://vm.tiktok.com/failure/';
    $service = Mockery::mock(TiktokService::class);
    $service->shouldReceive('download')->once()->andThrow(new RuntimeException('source unavailable'));
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->once()->withArgs(function ($endpoint, $body) {
        expect($endpoint)->toEndWith('/editMessageText');
        expect(json_decode($body, true)['text'])->toBe(__('telegram.tiktok.error'));

        return true;
    })->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    (new UploadTiktokJob(tiktokInlineUpdate($url, true), $url))->handle($service);
    expect(Cache::has(TiktokInlineService::cacheKey($url)))->toBeFalse();
});
