<?php

use App\Auth\TelegramGuard;
use App\Jobs\Telegram\HandleUpdateJob;
use App\Jobs\Telegram\Tiktok\UploadTiktokJob;
use App\Telegram\Keyboards\Inline\Soundcloud\Track\TrackInlineKeyboardFactory;
use App\Telegram\Middlewares\AuthMiddleware;
use Illuminate\Support\Facades\Bus;
use Lowel\Telepath\Core\Router\TelegramDispatcher;
use Phptg\BotApi\Type\Update\Update;

it('handles authenticated webhook updates without queueing the update', function () {
    config(['telepath.hook.secret' => 'test-secret']);
    Bus::fake();
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-secret')
        ->postJson('/api/webhook', ['update_id' => 42])->assertOk();
    Bus::assertNotDispatched(HandleUpdateJob::class);
});

it('routes a TikTok message with Telepath 1 and dispatches a download', function () {
    Bus::fake();
    config(['telepath.profiles.default.chat_id_fallback' => null]);
    app()->instance(AuthMiddleware::class, new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
    $update = Update::fromJson(json_encode([
        'update_id' => 43,
        'message' => [
            'message_id' => 1, 'date' => time(),
            'chat' => ['id' => 123, 'type' => 'private'],
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
            'text' => 'https://vm.tiktok.com/ABC/',
        ],
    ]));
    app(TelegramDispatcher::class)->dispatch($update);
    Bus::assertDispatched(UploadTiktokJob::class, fn ($job) => $job->url === 'https://vm.tiktok.com/ABC/' && $job->queue === 'downloads');
});

it('builds track URL buttons using Telepath 1 setters', function () {
    $markup = (new TrackInlineKeyboardFactory)->make([
        'song_url' => 'https://soundcloud.com/test/song',
        'cover_url' => 'https://example.com/cover.jpg',
    ])->build();
    $buttons = array_merge(...$markup->inlineKeyboard);
    expect(array_column($buttons, 'url'))->toContain('https://soundcloud.com/test/song', 'https://example.com/cover.jpg');
});

it('keeps the application user guard separate from the SDK guard', function () {
    expect(app('auth')->guard('telegram'))->toBeInstanceOf(TelegramGuard::class);
});
