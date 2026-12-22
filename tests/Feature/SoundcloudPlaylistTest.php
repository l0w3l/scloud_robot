<?php

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Jobs\Telegram\Soundcloud\UploadSoundcloudPlaylistJob;
use App\Jobs\Telegram\Soundcloud\UploadSoundcloudPlaylistTrackJob;
use App\Models\SoundcloudTrack;
use App\Services\Telegram\SoundcloudPlaylistPresenter;
use App\Services\Telegram\SoundcloudPlaylistRunStore;
use App\Services\Telegram\TelegramService;
use App\Services\Telegram\TelegramServiceInterface;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use App\Services\YtDlp\YtDlpServiceFactory;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons\CancelSoundcloudPlaylistButton;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons\ConfirmSoundcloudPlaylistButton;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\TransportInterface;
use Phptg\BotApi\Type\Update\Update;

uses(RefreshDatabase::class);

function playlistApiTrack(int $id, string $title, bool $drm = false, int $duration = 180000): array
{
    return [
        'id' => $id,
        'title' => $title,
        'permalink_url' => "https://soundcloud.com/artist/track-{$id}",
        'duration' => $duration,
        'full_duration' => $duration,
        'streamable' => true,
        'policy' => $drm ? 'MONETIZE' : 'ALLOW',
        'user' => ['id' => 1, 'username' => 'Artist'],
        'media' => ['transcodings' => [[
            'url' => $drm
                ? "https://api-v2.soundcloud.com/media/{$id}/stream/cbc-encrypted-hls"
                : "https://api-v2.soundcloud.com/media/{$id}/stream/progressive",
            'preset' => 'aac_160k',
            'format' => ['protocol' => $drm ? 'cbc-encrypted-hls' : 'progressive'],
        ]]],
    ];
}

it('resolves SoundCloud playlists through the API and filters unplayable tracks', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('a', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
    ]);
    Http::fake([
        'api-v2.soundcloud.com/resolve*' => Http::response([
            'kind' => 'playlist',
            'title' => 'Test Set',
            'permalink_url' => 'https://soundcloud.com/artist/sets/test',
            'user' => ['id' => 1, 'username' => 'artist', 'full_name' => 'Artist Name'],
            'tracks' => [
                ['id' => 101],
                ['id' => 102],
                ['id' => 103],
                ['id' => 101],
            ],
        ]),
        'api-v2.soundcloud.com/tracks*' => Http::response([
            playlistApiTrack(102, 'DRM Track', true),
            playlistApiTrack(101, 'Playable Track'),
            playlistApiTrack(103, 'Short Track', false, 10000),
        ]),
    ]);
    Process::fake();

    $playlist = (new SoundcloudService)->getPlaylistInfo('https://soundcloud.com/artist/sets/test');

    expect($playlist->title)->toBe('Test Set')
        ->and($playlist->uploader)->toBe('Artist Name')
        ->and($playlist->webpage_url)->toBe('https://soundcloud.com/artist/sets/test')
        ->and($playlist->tracks?->count())->toBe(1)
        ->and($playlist->tracks?->items()[0]->soundcloud_id)->toBe(101)
        ->and($playlist->tracks?->items()[0]->title)->toBe('Playable Track');
    Process::assertNothingRan();
    Http::assertSent(function ($request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);

        return str_contains($request->url(), 'api-v2.soundcloud.com/resolve')
            && ($params['url'] ?? null) === 'https://soundcloud.com/artist/sets/test'
            && ($params['client_id'] ?? null) === str_repeat('a', 32);
    });
    Http::assertSent(function ($request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);

        return str_contains($request->url(), 'api-v2.soundcloud.com/tracks')
            && ($params['ids'] ?? null) === '101,102,103'
            && ($params['client_id'] ?? null) === str_repeat('a', 32);
    });
});

it('resolves SoundCloud playlist links including short share links', function () {
    Http::fake([
        'on.soundcloud.com/short-set' => Http::response('', 302, [
            'Location' => 'https://soundcloud.com/artist/sets/test?si=secret',
        ]),
    ]);
    $service = new TelegramService(app(YtDlpServiceFactory::class));

    expect($service->resolveSoundcloudPlaylistLink('https://soundcloud.com/artist/sets/test?si=abc'))
        ->toBe('https://soundcloud.com/artist/sets/test')
        ->and($service->resolveSoundcloudPlaylistLink('https://on.soundcloud.com/short-set'))
        ->toBe('https://soundcloud.com/artist/sets/test')
        ->and($service->resolveSoundcloudLink('https://on.soundcloud.com/short-set'))
        ->toBeNull();
    Http::assertSentCount(1);
});

it('asks for confirmation with a bright button and stores the pending playlist', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('a', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
        'ytdlp.playlist_max_tracks' => 2,
    ]);
    Http::fake([
        'api-v2.soundcloud.com/resolve*' => Http::response([
            'kind' => 'playlist',
            'title' => 'Test Set',
            'permalink_url' => 'https://soundcloud.com/artist/sets/test',
            'user' => ['id' => 1, 'username' => 'artist', 'full_name' => 'Artist Name'],
            'tracks' => [
                ['id' => 201],
                ['id' => 202],
                ['id' => 203],
            ],
        ]),
        'api-v2.soundcloud.com/tracks*' => Http::response([
            playlistApiTrack(201, 'First Track'),
            playlistApiTrack(202, 'Second Track'),
            playlistApiTrack(203, 'Third Track'),
        ]),
    ]);
    Process::fake();
    Bus::fake();

    $posts = [];
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->zeroOrMoreTimes()->andReturnUsing(function ($endpoint, $body) use (&$posts) {
        $posts[] = [$endpoint, json_decode($body, true)];
        if (str_ends_with($endpoint, '/sendMessage') || str_ends_with($endpoint, '/sendRichMessage')) {
            return new ApiResponse(200, json_encode(['ok' => true, 'result' => [
                'message_id' => 55,
                'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
            ]]));
        }

        return new ApiResponse(200, '{"ok":true,"result":true}');
    });
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    $update = Update::fromJson(json_encode([
        'update_id' => 501,
        'message' => [
            'message_id' => 1,
            'date' => time(),
            'chat' => ['id' => 123, 'type' => 'private'],
            'from' => ['id' => 77, 'is_bot' => false, 'first_name' => 'Test'],
            'text' => 'https://soundcloud.com/artist/sets/test',
        ],
    ]));

    (new UploadSoundcloudPlaylistJob($update, 'https://soundcloud.com/artist/sets/test'))->handle();

    Bus::assertNotDispatched(UploadSoundcloudPlaylistTrackJob::class);

    $edit = collect($posts)->first(fn (array $post) => str_ends_with($post[0], '/editMessageText'));
    expect($edit)->not->toBeNull()
        ->and($edit[1])->not->toHaveKey('reply_markup')
        ->and($edit[1]['rich_message']['html'])->toContain('Test Set')
        ->and($edit[1]['rich_message']['html'])->toContain('Tracks to download: 2')
        ->and($edit[1]['rich_message']['html'])->toContain('<tg-emoji')
        ->and($edit[1]['rich_message']['html'])->toContain('First Track')
        ->and($edit[1]['rich_message']['html'])->toContain('<tg-button-row')
        ->and($edit[1]['rich_message']['html'])->toContain('style="success"')
        ->and($edit[1]['rich_message']['html'])->toContain('style="danger"')
        ->and($edit[1]['rich_message']['html'])->toContain('Download 2');

    $html = $edit[1]['rich_message']['html'];
    $prefix = ConfirmSoundcloudPlaylistButton::getCallbackDataId();
    preg_match_all('/data="([^"]+)"/', $html, $matches);
    $confirmData = collect($matches[1])->first(fn (string $data) => str_starts_with($data, $prefix));
    expect($confirmData)->not->toBeNull()
        ->and(collect($matches[1])->contains(fn (string $data) => str_starts_with($data, CancelSoundcloudPlaylistButton::getCallbackDataId())))->toBeTrue();
    expect(strlen($confirmData))->toBeLessThanOrEqual(64);

    $token = substr($confirmData, strlen($prefix));
    $cached = Cache::get('soundcloud:playlist:pending:'.$token);
    expect($cached)->toBeArray()
        ->and($cached['total'])->toBe(2)
        ->and($cached['available'])->toBe(3)
        ->and($cached['chat_id'])->toBe(123)
        ->and($cached['message_id'])->toBe(55)
        ->and($cached['user_id'])->toBe(77)
        ->and($cached['tracks'])->toHaveCount(2)
        ->and($cached['tracks'][0]['url'])->toBe('https://soundcloud.com/artist/track-201');
    Process::assertNothingRan();
});

it('starts playlist downloads when the confirmation button is clicked', function () {
    config(['ytdlp.playlist_max_tracks' => 50]);
    Bus::fake();
    $token = 'confirm-token';
    Cache::put('soundcloud:playlist:pending:'.$token, [
        'playlist_url' => 'https://soundcloud.com/artist/sets/test',
        'title' => 'Test Set',
        'uploader' => 'Artist Name',
        'available' => 2,
        'total' => 2,
        'tracks' => [
            ['url' => 'https://soundcloud.com/artist/track-201', 'title' => 'First Track'],
            ['url' => 'https://soundcloud.com/artist/track-202', 'title' => 'Second Track'],
        ],
        'chat_id' => 123,
        'message_id' => 55,
        'user_id' => 77,
    ], now()->addMinutes(30));

    $posts = [];
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->zeroOrMoreTimes()->andReturnUsing(function ($endpoint, $body) use (&$posts) {
        $posts[] = [$endpoint, json_decode($body, true)];

        return new ApiResponse(200, '{"ok":true,"result":true}');
    });
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    $update = Update::fromJson(json_encode([
        'update_id' => 510,
        'callback_query' => [
            'id' => 'confirm-callback',
            'from' => ['id' => 77, 'is_bot' => false, 'first_name' => 'Test'],
            'message' => [
                'message_id' => 55,
                'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
                'text' => 'Test Set',
            ],
            'chat_instance' => 'instance',
            'data' => ConfirmSoundcloudPlaylistButton::getCallbackDataId().$token,
        ],
    ]));

    Extrasense::imaginate($update, fn () => (new ConfirmSoundcloudPlaylistButton)->handle());

    expect(Cache::has('soundcloud:playlist:pending:'.$token))->toBeFalse();
    Bus::assertDispatchedTimes(UploadSoundcloudPlaylistTrackJob::class, 2);
    Bus::assertDispatched(UploadSoundcloudPlaylistTrackJob::class, fn (UploadSoundcloudPlaylistTrackJob $job) => $job->trackUrl === 'https://soundcloud.com/artist/track-201'
        && $job->position === 1
        && $job->total === 2
        && $job->chatId === 123
        && $job->statusMessageId === 55
        && $job->token === $token
        && $job->queue === 'downloads');
    Bus::assertDispatched(UploadSoundcloudPlaylistTrackJob::class, fn (UploadSoundcloudPlaylistTrackJob $job) => $job->trackUrl === 'https://soundcloud.com/artist/track-202'
        && $job->position === 2
        && $job->total === 2
        && $job->token === $token);

    $run = Cache::get('soundcloud:playlist:run:'.$token);
    expect($run)->toBeArray()
        ->and($run['total'])->toBe(2)
        ->and($run['tracks'][0]['status'])->toBe('pending')
        ->and($run['tracks'][1]['title'])->toBe('Second Track');

    $edit = collect($posts)->first(fn (array $post) => str_ends_with($post[0], '/editMessageText'));
    expect($edit)->not->toBeNull()
        ->and($edit[1])->not->toHaveKey('reply_markup')
        ->and($edit[1]['rich_message']['html'])->toContain('Test Set')
        ->and($edit[1]['rich_message']['html'])->toContain('▱▱▱▱▱▱▱▱▱▱')
        ->and($edit[1]['rich_message']['html'])->toContain('0/2')
        ->and($edit[1]['rich_message']['html'])->toContain('Queued: 2')
        ->and($edit[1]['rich_message']['html'])->toContain('Starting download');
});

it('cancels a pending playlist from the cancel button', function () {
    $token = 'cancel-token';
    Cache::put('soundcloud:playlist:pending:'.$token, [
        'playlist_url' => 'https://soundcloud.com/artist/sets/test',
        'title' => 'Test Set',
        'uploader' => 'Artist Name',
        'available' => 2,
        'total' => 2,
        'tracks' => [
            ['url' => 'https://soundcloud.com/artist/track-201', 'title' => 'First Track'],
        ],
        'chat_id' => 123,
        'message_id' => 55,
        'user_id' => 77,
    ], now()->addMinutes(30));

    $posts = [];
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->zeroOrMoreTimes()->andReturnUsing(function ($endpoint, $body) use (&$posts) {
        $posts[] = [$endpoint, json_decode($body, true)];

        return new ApiResponse(200, '{"ok":true,"result":true}');
    });
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    $update = Update::fromJson(json_encode([
        'update_id' => 520,
        'callback_query' => [
            'id' => 'cancel-callback',
            'from' => ['id' => 77, 'is_bot' => false, 'first_name' => 'Test'],
            'message' => [
                'message_id' => 55,
                'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
                'text' => 'Test Set',
            ],
            'chat_instance' => 'instance',
            'data' => CancelSoundcloudPlaylistButton::getCallbackDataId().$token,
        ],
    ]));

    Extrasense::imaginate($update, fn () => (new CancelSoundcloudPlaylistButton)->handle());

    expect(Cache::has('soundcloud:playlist:pending:'.$token))->toBeFalse();
    $edit = collect($posts)->first(fn (array $post) => str_ends_with($post[0], '/editMessageText'));
    expect($edit)->not->toBeNull()
        ->and($edit[1])->not->toHaveKey('reply_markup')
        ->and($edit[1]['rich_message']['html'])->toContain('Playlist download cancelled.');
});

it('renders loaded tracks as a checklist in the rich progress message', function () {
    $html = app(SoundcloudPlaylistPresenter::class)->progress([
        'title' => 'Mix',
        'total' => 2,
        'tracks' => [
            ['title' => 'First Track', 'url' => 'https://soundcloud.com/a/b', 'status' => 'done', 'percent' => null, 'finished' => true],
            ['title' => 'Second <Track>', 'url' => 'https://soundcloud.com/a/c', 'status' => 'download', 'percent' => 50, 'finished' => false],
        ],
    ], true);

    expect($html)->toContain('<input type="checkbox" checked>')
        ->and($html)->toContain('<a href="https://soundcloud.com/a/b">First Track</a>')
        ->and($html)->toContain('<b>2/2</b>')
        ->and($html)->toContain('75%')
        ->and($html)->toContain('Second &lt;Track&gt;')
        ->and($html)->toContain('50%')
        ->and($html)->toContain('<tg-emoji')
        ->and($html)->not->toContain('tp-button-row');
});

it('reuses a cached SoundCloud track for a playlist without replying to the link', function () {
    $track = SoundcloudTrack::create([
        'soundcloud_id' => 301,
        'file_id' => 'cached-file',
        'uploader' => 'Artist',
        'uploader_id' => 1,
        'timestamp' => now(),
        'title' => 'Cached Track',
        'track' => 'Cached Track',
        'duration' => 180,
        'page_url' => 'https://soundcloud.com/artist/track-301',
    ]);
    $service = Mockery::mock(TelegramServiceInterface::class);
    $service->shouldReceive('collectSoundcloudMetadata')->once()->andReturn(SoundcloudTrackInfoData::from([
        'id' => 301,
        'uploader' => 'Artist',
        'title' => 'Cached Track',
        'webpage_url' => 'https://soundcloud.com/artist/track-301',
        'page_url' => 'https://soundcloud.com/artist/track-301',
    ]));
    app()->instance(TelegramServiceInterface::class, $service);
    $runToken = 'cached-run';
    app(SoundcloudPlaylistRunStore::class)->create($runToken, 'Test Set', [
        ['url' => 'https://soundcloud.com/artist/track-301', 'title' => 'Cached Track'],
        ['url' => 'https://soundcloud.com/artist/track-302', 'title' => 'Second Track'],
    ]);

    $posts = [];
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->zeroOrMoreTimes()->andReturnUsing(function ($endpoint, $body) use (&$posts) {
        $posts[] = [$endpoint, json_decode($body, true)];
        if (str_ends_with($endpoint, '/sendAudio')) {
            return new ApiResponse(200, json_encode(['ok' => true, 'result' => [
                'message_id' => 66,
                'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
                'audio' => ['file_id' => 'cached-file', 'file_unique_id' => 'unique', 'duration' => 180],
            ]]));
        }

        return new ApiResponse(200, '{"ok":true,"result":true}');
    });
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    Process::fake();
    $update = Update::fromJson(json_encode([
        'update_id' => 502,
        'message' => [
            'message_id' => 1,
            'date' => time(),
            'chat' => ['id' => 123, 'type' => 'private'],
            'from' => ['id' => 77, 'is_bot' => false, 'first_name' => 'Test'],
            'text' => 'https://soundcloud.com/artist/sets/test',
        ],
    ]));

    (new UploadSoundcloudPlaylistTrackJob(
        context: $update,
        trackUrl: 'https://soundcloud.com/artist/track-301',
        trackTitle: 'Cached Track',
        playlistTitle: 'Test Set',
        position: 1,
        total: 2,
        chatId: 123,
        statusMessageId: 55,
        token: $runToken,
    ))->handle();

    $audioPost = collect($posts)->first(fn (array $post) => str_ends_with($post[0], '/sendAudio'));
    expect($audioPost)->not->toBeNull()
        ->and($audioPost[1]['audio'])->toBe('cached-file')
        ->and($audioPost[1])->not->toHaveKey('reply_parameters')
        ->and($track->fresh()->file_id)->toBe('cached-file');
    $statusPost = collect($posts)->last(fn (array $post) => str_ends_with($post[0], '/editMessageText'));
    expect($statusPost)->not->toBeNull()
        ->and($statusPost[1]['rich_message']['html'])->toContain('▰▰▰▰▰▱▱▱▱▱')
        ->and($statusPost[1]['rich_message']['html'])->toContain('1/2')
        ->and($statusPost[1]['rich_message']['html'])->toContain('50%')
        ->and($statusPost[1]['rich_message']['html'])->toContain('<input type="checkbox" checked>')
        ->and($statusPost[1]['rich_message']['html'])->toContain('<a href="https://soundcloud.com/artist/track-301">Cached Track</a>')
        ->and($statusPost[1]['rich_message']['html'])->toContain('<tg-emoji');
    $run = Cache::get('soundcloud:playlist:run:'.$runToken);
    expect($run['tracks'][0]['status'])->toBe('done')
        ->and($run['tracks'][0]['finished'])->toBeTrue()
        ->and($run['tracks'][1]['status'])->toBe('pending');
    Process::assertNothingRan();
});
