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

it('resolves SoundCloud profile links and short share links', function () {
    Http::fake([
        'on.soundcloud.com/short-user' => Http::response('', 302, [
            'Location' => 'https://soundcloud.com/artist?si=secret',
        ]),
    ]);
    $service = new TelegramService(app(YtDlpServiceFactory::class));

    expect($service->resolveSoundcloudProfileLink('https://soundcloud.com/artist?si=abc'))
        ->toBe('https://soundcloud.com/artist')
        ->and($service->resolveSoundcloudProfileLink('https://soundcloud.com/artist/'))
        ->toBe('https://soundcloud.com/artist')
        ->and($service->resolveSoundcloudProfileLink('https://soundcloud.com/artist/sets/test'))
        ->toBeNull()
        ->and($service->resolveSoundcloudProfileLink('https://soundcloud.com/artist/track'))
        ->toBeNull()
        ->and($service->resolveSoundcloudProfileLink('https://soundcloud.com/discover'))
        ->toBeNull()
        ->and($service->resolveSoundcloudProfileLink('https://on.soundcloud.com/short-user'))
        ->toBe('https://soundcloud.com/artist')
        ->and($service->resolveSoundcloudLink('https://soundcloud.com/artist'))
        ->toBeNull();
    Http::assertSentCount(1);
});

it('resolves SoundCloud profile tracks with pagination and filtering', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('a', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
        'ytdlp.profile_max_tracks' => 3,
    ]);
    Http::fake(function ($request) {
        if (str_contains($request->url(), 'api-v2.soundcloud.com/resolve')) {
            return Http::response([
                'kind' => 'user',
                'id' => 900,
                'username' => 'artist',
                'full_name' => 'Artist Name',
                'permalink_url' => 'https://soundcloud.com/artist',
                'track_count' => 4,
            ]);
        }
        if (str_contains($request->url(), 'offset=cursor2')) {
            return Http::response([
                'collection' => [
                    playlistApiTrack(403, 'Short Track', false, 10000),
                    playlistApiTrack(404, 'Third Track'),
                    playlistApiTrack(405, 'Fourth Track'),
                ],
                'next_href' => 'https://api-v2.soundcloud.com/users/900/tracks?offset=cursor3',
            ]);
        }

        return Http::response([
            'collection' => [
                playlistApiTrack(401, 'First Track'),
                playlistApiTrack(402, 'DRM Track', true),
            ],
            'next_href' => 'https://api-v2.soundcloud.com/users/900/tracks?limit=50&linked_partitioning=1&offset=cursor2',
        ]);
    });
    Process::fake();

    $profile = (new SoundcloudService)->getProfileInfo('https://soundcloud.com/artist');

    expect($profile->title)->toBe('Artist Name')
        ->and($profile->uploader)->toBe('artist')
        ->and($profile->webpage_url)->toBe('https://soundcloud.com/artist')
        ->and($profile->tracks?->count())->toBe(3)
        ->and(array_map(fn (SoundcloudTrackInfoData $track) => $track->soundcloud_id, $profile->tracks?->items() ?? []))
        ->toBe([401, 404, 405]);
    Process::assertNothingRan();
    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'api-v2.soundcloud.com/users/900/tracks')
            && str_contains($request->url(), 'offset=cursor2')
            && str_contains($request->url(), 'client_id='.str_repeat('a', 32));
    });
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
        ->and($cached['tracks'][0]['url'])->toBe('https://soundcloud.com/artist/track-201')
        ->and($cached['tracks'][0]['soundcloud_id'])->toBe(201)
        ->and($cached['tracks'][0]['duration'])->toBe(180.0);
    Process::assertNothingRan();
});

it('asks for confirmation when a SoundCloud profile link is sent', function () {
    config([
        'services.soundcloud.client_id' => str_repeat('a', 32),
        'services.soundcloud.base_url' => 'https://api-v2.soundcloud.com',
        'ytdlp.profile_max_tracks' => 2,
    ]);
    Http::fake([
        'api-v2.soundcloud.com/resolve*' => Http::response([
            'kind' => 'user',
            'id' => 900,
            'username' => 'artist',
            'full_name' => 'Artist Name',
            'permalink_url' => 'https://soundcloud.com/artist',
            'track_count' => 3,
        ]),
        'api-v2.soundcloud.com/users/900/tracks*' => Http::response([
            'collection' => [
                playlistApiTrack(601, 'First Track'),
                playlistApiTrack(602, 'Second Track'),
                playlistApiTrack(603, 'Third Track'),
            ],
        ]),
    ]);
    Process::fake();
    Bus::fake();

    $posts = [];
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->zeroOrMoreTimes()->andReturnUsing(function ($endpoint, $body) use (&$posts) {
        $posts[] = [$endpoint, json_decode($body, true)];
        if (str_ends_with($endpoint, '/sendRichMessage')) {
            return new ApiResponse(200, json_encode(['ok' => true, 'result' => [
                'message_id' => 77,
                'date' => time(),
                'chat' => ['id' => 123, 'type' => 'private'],
            ]]));
        }

        return new ApiResponse(200, '{"ok":true,"result":true}');
    });
    SpiritBox::swap(new TelegramBotApi('test', transport: $transport));
    $update = Update::fromJson(json_encode([
        'update_id' => 502,
        'message' => [
            'message_id' => 1,
            'date' => time(),
            'chat' => ['id' => 123, 'type' => 'private'],
            'from' => ['id' => 77, 'is_bot' => false, 'first_name' => 'Test'],
            'text' => 'https://soundcloud.com/artist',
        ],
    ]));

    (new UploadSoundcloudPlaylistJob($update, 'https://soundcloud.com/artist', 'profile'))->handle();

    $edit = collect($posts)->first(fn (array $post) => str_ends_with($post[0], '/editMessageText'));
    expect($edit)->not->toBeNull()
        ->and($edit[1]['rich_message']['html'])->toContain('Profile «Artist Name»')
        ->and($edit[1]['rich_message']['html'])->toContain('Download tracks from this profile?')
        ->and($edit[1]['rich_message']['html'])->toContain('3 available — downloading the first 2 (limit).')
        ->and($edit[1]['rich_message']['html'])->toContain('Download 2')
        ->and($edit[1]['rich_message']['html'])->toContain('First Track');
    $html = $edit[1]['rich_message']['html'];
    preg_match_all('/data="([^"]+)"/', $html, $matches);
    $prefix = ConfirmSoundcloudPlaylistButton::getCallbackDataId();
    $confirmData = collect($matches[1])->first(fn (string $data) => str_starts_with($data, $prefix));
    $token = substr((string) $confirmData, strlen($prefix));
    $cached = Cache::get('soundcloud:playlist:pending:'.$token);
    expect($cached)->toBeArray()
        ->and($cached['type'])->toBe('profile')
        ->and($cached['title'])->toBe('Artist Name')
        ->and($cached['tracks'])->toHaveCount(2)
        ->and($cached['tracks'][0]['soundcloud_id'])->toBe(601);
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
            ['url' => 'https://soundcloud.com/artist/track-201', 'title' => 'First Track', 'soundcloud_id' => 201, 'uploader' => 'Artist', 'duration' => 180.0],
            ['url' => 'https://soundcloud.com/artist/track-202', 'title' => 'Second Track', 'soundcloud_id' => 202, 'uploader' => 'Artist', 'duration' => 200.0],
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
        && $job->soundcloudId === 201
        && $job->trackUploader === 'Artist'
        && $job->trackDuration === 180.0
        && $job->queue === 'downloads');
    Bus::assertDispatched(UploadSoundcloudPlaylistTrackJob::class, fn (UploadSoundcloudPlaylistTrackJob $job) => $job->trackUrl === 'https://soundcloud.com/artist/track-202'
        && $job->position === 2
        && $job->total === 2
        && $job->token === $token
        && $job->soundcloudId === 202);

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
    $message = app(SoundcloudPlaylistPresenter::class)->progress([
        'title' => 'Mix',
        'total' => 2,
        'tracks' => [
            ['title' => 'First Track', 'url' => 'https://soundcloud.com/a/b', 'status' => 'done', 'percent' => null, 'finished' => true],
            ['title' => 'Second <Track>', 'url' => 'https://soundcloud.com/a/c', 'status' => 'download', 'percent' => 50, 'finished' => false],
        ],
    ], true);
    $html = $message->html ?? '';

    expect($html)->toContain('<input type="checkbox" checked>')
        ->and($html)->toContain('<a href="https://soundcloud.com/a/b">First Track</a>')
        ->and($html)->toContain('<b>2/2</b>')
        ->and($html)->toContain('75%')
        ->and($html)->toContain('Second &lt;Track&gt;')
        ->and($html)->toContain('50%')
        ->and($html)->toContain('<tg-emoji')
        ->and($html)->not->toContain('tp-button-row')
        ->and($message->media)->toBeNull();
});

it('embeds downloaded tracks as audio blocks in the rich progress message', function () {
    $message = app(SoundcloudPlaylistPresenter::class)->progress([
        'title' => 'Mix',
        'total' => 2,
        'tracks' => [
            [
                'title' => 'First Track',
                'url' => 'https://soundcloud.com/a/b',
                'status' => 'done',
                'percent' => null,
                'finished' => true,
                'file_id' => 'cached-file',
                'uploader' => 'Artist',
                'duration' => 180.4,
            ],
            ['title' => 'Second Track', 'url' => 'https://soundcloud.com/a/c', 'status' => 'protected', 'percent' => null, 'finished' => true],
        ],
    ], true);
    $html = $message->html ?? '';

    expect($html)->toContain('<figure><audio src="tg://audio?id=audio-1"></audio><figcaption><a href="https://soundcloud.com/a/b">First Track</a></figcaption></figure>')
        ->and($html)->toContain('<input type="checkbox"> <a href="https://soundcloud.com/a/c">Second Track</a>')
        ->and($message->media)->toHaveCount(1)
        ->and($message->media[0]->id)->toBe('audio-1')
        ->and($message->media[0]->media->media)->toBe('cached-file')
        ->and($message->media[0]->media->title)->toBe('First Track')
        ->and($message->media[0]->media->performer)->toBe('Artist')
        ->and($message->media[0]->media->duration)->toBe(180);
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
    $service->shouldReceive('collectSoundcloudMetadata')->never();
    app()->instance(TelegramServiceInterface::class, $service);
    $runToken = 'cached-run';
    app(SoundcloudPlaylistRunStore::class)->create($runToken, 'Test Set', [
        ['url' => 'https://soundcloud.com/artist/track-301', 'title' => 'Cached Track', 'soundcloud_id' => 301],
        ['url' => 'https://soundcloud.com/artist/track-302', 'title' => 'Second Track', 'soundcloud_id' => 302],
    ]);

    $posts = [];
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->zeroOrMoreTimes()->andReturnUsing(function ($endpoint, $body) use (&$posts) {
        $posts[] = [$endpoint, json_decode($body, true)];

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
        soundcloudId: 301,
    ))->handle();

    expect(collect($posts)->contains(fn (array $post) => str_ends_with($post[0], '/sendAudio')))->toBeFalse()
        ->and($track->fresh()->file_id)->toBe('cached-file');
    $statusPost = collect($posts)->last(fn (array $post) => str_ends_with($post[0], '/editMessageText'));
    expect($statusPost)->not->toBeNull()
        ->and($statusPost[1]['rich_message']['html'])->toContain('▰▰▰▰▰▱▱▱▱▱')
        ->and($statusPost[1]['rich_message']['html'])->toContain('1/2')
        ->and($statusPost[1]['rich_message']['html'])->toContain('50%')
        ->and($statusPost[1]['rich_message']['html'])->toContain('<figure><audio src="tg://audio?id=audio-1"></audio><figcaption><a href="https://soundcloud.com/artist/track-301">Cached Track</a></figcaption></figure>')
        ->and($statusPost[1]['rich_message']['html'])->toContain('<tg-emoji')
        ->and($statusPost[1]['rich_message']['media'][0]['id'])->toBe('audio-1')
        ->and($statusPost[1]['rich_message']['media'][0]['media']['type'])->toBe('audio')
        ->and($statusPost[1]['rich_message']['media'][0]['media']['media'])->toBe('cached-file')
        ->and($statusPost[1]['rich_message']['media'][0]['media']['title'])->toBe('Cached Track')
        ->and($statusPost[1]['rich_message']['media'][0]['media']['performer'])->toBe('Artist');
    $run = Cache::get('soundcloud:playlist:run:'.$runToken);
    expect($run['tracks'][0]['status'])->toBe('done')
        ->and($run['tracks'][0]['finished'])->toBeTrue()
        ->and($run['tracks'][0]['file_id'])->toBe('cached-file')
        ->and($run['tracks'][1]['status'])->toBe('pending');
    Process::assertNothingRan();
});
