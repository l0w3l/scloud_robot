<?php

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Jobs\Telegram\HandleUpdateJob;
use App\Services\Telegram\Inline\InlineAnswer;
use App\Services\Telegram\Inline\InlineRequestContext;
use App\Services\Telegram\Inline\InlineSourceProcess;
use App\Services\Telegram\Inline\SupersededInlineRequest;
use App\Services\Telegram\TelegramServiceInterface;
use App\Telegram\Handlers\Inline\SearchTracksHandler;
use App\Telegram\Middlewares\AuthMiddleware;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Lowel\Telepath\Core\Router\TelegramDispatcher;
use Phptg\BotApi\Type\Update\Update;

function responsiveInlineUpdate(string $text = 'music', string $id = 'query-1', int $userId = 123): Update
{
    return Update::fromJson(json_encode([
        'update_id' => 100,
        'inline_query' => ['id' => $id, 'query' => $text, 'offset' => '',
            'from' => ['id' => $userId, 'is_bot' => false, 'first_name' => 'Test']],
    ]));
}

beforeEach(function () {
    config(['telepath.hook.secret' => 'test-secret', 'telepath.profiles.default.chat_id_fallback' => null]);
    app()->instance(AuthMiddleware::class, new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
});

it('answers short Cyrillic queries immediately without source work or queue jobs', function () {
    Bus::fake();
    Process::fake();
    Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);
    $service = Mockery::mock(TelegramServiceInterface::class);
    $service->shouldNotReceive('resolveSoundcloudLink', 'smartSoundcloudSearch', 'collectYoutubeMetadata');
    app()->instance(TelegramServiceInterface::class, $service);
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-secret')
        ->postJson('/api/webhook', json_decode(responsiveInlineUpdate('р')->getRaw(), true))->assertOk();
    Bus::assertNothingDispatched();
    Process::assertNothingRan();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/answerInlineQuery') && $request['results'] === []);
});

it('answers a live SoundCloud API search synchronously without spawning yt-dlp', function () {
    Bus::fake();
    config(['services.soundcloud.client_id' => str_repeat('a', 32)]);
    Http::fake([
        'api-v2.soundcloud.com/search/tracks*' => Http::response(['collection' => []]),
        '*' => Http::response(['ok' => true, 'result' => true]),
    ]);
    Process::fake();
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-secret')
        ->postJson('/api/webhook', json_decode(responsiveInlineUpdate()->getRaw(), true))->assertOk();
    Process::assertNothingRan();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/answerInlineQuery') && $request['results'] === []);
    Bus::assertNothingDispatched();
    expect(app(InlineRequestContext::class)->active())->toBeFalse();
});

it('continues SoundCloud inline pagination when filtered search results are fewer than the page limit', function () {
    Bus::fake();
    Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);
    Process::fake();
    $service = Mockery::mock(TelegramServiceInterface::class);
    $service->shouldReceive('resolveSoundcloudLink')->once()->andReturnNull();
    $service->shouldReceive('resolveYoutubeLink')->once()->andReturnNull();
    $service->shouldReceive('smartSoundcloudSearch')->once()->andReturn([
        'tracks' => [SoundcloudTrackInfoData::from([
            'id' => 71,
            'uploader' => 'Artist',
            'title' => 'Playable Track',
            'webpage_url' => 'https://soundcloud.com/artist/playable',
            'page_url' => 'https://soundcloud.com/artist/playable',
            'thumbnails' => [['url' => 'https://i1.sndcdn.com/artworks-track-original.jpg', 'width' => null, 'height' => null]],
        ])],
        'next_offset' => 20,
    ]);
    app()->instance(TelegramServiceInterface::class, $service);
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-secret')
        ->postJson('/api/webhook', json_decode(responsiveInlineUpdate('test')->getRaw(), true))->assertOk();
    Process::assertNothingRan();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/answerInlineQuery')
        && count($request['results'] ?? []) === 1
        && ($request['next_offset'] ?? null) === '20');
    Bus::assertNothingDispatched();
});

it('bounds a fallback yt-dlp search process to four seconds and sends its answer synchronously', function () {
    Bus::fake();
    config(['services.soundcloud.client_id' => str_repeat('a', 32)]);
    Http::fake([
        'api-v2.soundcloud.com/search/tracks*' => Http::response('unavailable', 503),
        '*' => Http::response(['ok' => true, 'result' => true]),
    ]);
    Process::fake(['*' => Process::result(output: '{"entries":[]}')]);
    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-secret')
        ->postJson('/api/webhook', json_decode(responsiveInlineUpdate()->getRaw(), true))->assertOk();
    Process::assertRan(fn ($process) => $process->timeout <= 4 && $process->timeout > 0);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/answerInlineQuery'));
    Bus::assertNothingDispatched();
    expect(app(InlineRequestContext::class)->active())->toBeFalse();
});

it('drops a superseded query without sending an old answer', function () {
    Http::fake();
    $old = new InlineRequestContext;
    $new = new InlineRequestContext;
    $old->run(responsiveInlineUpdate('old', 'old-id'), function () use ($old, $new) {
        $new->run(responsiveInlineUpdate('new', 'new-id'), function () use ($old, $new) {
            expect($new->current())->toBeTrue()->and($old->current())->toBeFalse();
            expect((new InlineAnswer($old))->send('old-id', []))->toBeFalse();
        });
        expect($old->current())->toBeFalse();
    });
    Http::assertNothingSent();
});

it('does not let one user supersede another user', function () {
    $first = new InlineRequestContext;
    $second = new InlineRequestContext;
    $first->run(responsiveInlineUpdate('first', 'id-1', 123), function () use ($first, $second) {
        $second->run(responsiveInlineUpdate('second', 'id-2', 456), function () use ($first, $second) {
            expect($first->current())->toBeTrue()->and($second->current())->toBeTrue();
        });
    });
});

it('discards expired local requests before calling Telegram', function () {
    Http::fake();
    $context = new InlineRequestContext;
    $context->run(responsiveInlineUpdate(), function () use ($context) {
        (new ReflectionProperty($context, 'startedAt'))->setValue($context, microtime(true) - 9);
        expect((new InlineAnswer($context))->send('query-1', []))->toBeFalse();
    });
    Http::assertNothingSent();
});

it('retries an inline network failure once within bounded HTTP timeouts', function () {
    $attempts = 0;
    Http::fake(function ($request, $options) use (&$attempts) {
        expect($options['connect_timeout'])->toBeLessThanOrEqual(1);
        expect($options['timeout'])->toBeLessThanOrEqual(2);
        if (++$attempts === 1) {
            throw new ConnectionException('connection reset');
        }

        return Http::response(['ok' => true, 'result' => true]);
    });
    $context = app(InlineRequestContext::class);
    $context->run(responsiveInlineUpdate(), function () {
        expect(app(InlineAnswer::class)->send('query-1', []))->toBeTrue();
    });
    expect($attempts)->toBe(2);
});

it('does not retry a query rejected by Telegram as too old', function () {
    Http::fake(['*' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: query is too old'], 400)]);
    app(InlineRequestContext::class)->run(responsiveInlineUpdate(), fn () => app(InlineAnswer::class)->send('query-1', []));
    Http::assertSentCount(1);
});

it('drains legacy queued inline updates without replaying them', function () {
    $handler = Mockery::mock(SearchTracksHandler::class);
    $handler->shouldNotReceive('__invoke');
    app()->instance(SearchTracksHandler::class, $handler);
    (new HandleUpdateJob(responsiveInlineUpdate()->getRaw()))->handle(app(TelegramDispatcher::class));
});

it('does not let an out-of-order older update replace the latest query', function () {
    $new = new InlineRequestContext;
    $old = new InlineRequestContext;
    $update = json_decode(responsiveInlineUpdate('new', 'new-id')->getRaw(), true);
    $update['update_id'] = 101;
    $called = false;
    $new->run(Update::fromJson(json_encode($update)), function () use ($new, $old, &$called) {
        $old->run(responsiveInlineUpdate('old', 'old-id'), function () use (&$called) {
            $called = true;
        });
        expect($new->current())->toBeTrue();
    });
    expect($called)->toBeFalse();
});

it('stops an in-flight source process when its request is superseded', function () {
    $context = Mockery::mock(InlineRequestContext::class);
    $context->shouldReceive('active')->andReturn(true);
    $context->shouldReceive('current')->andReturn(true, false);
    $context->shouldReceive('sourceTimeout')->with(120)->andReturn(4);
    Process::fake(['*' => Process::describe()->iterations(10)->output('result')]);
    expect(fn () => (new InlineSourceProcess($context))->run(['yt-dlp', '-J', 'test']))
        ->toThrow(SupersededInlineRequest::class);
});
