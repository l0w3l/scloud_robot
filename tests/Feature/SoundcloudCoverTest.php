<?php

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Models\SoundcloudTrack;
use App\Services\Media\SoundcloudCoverService;
use App\Telegram\Handlers\Inline\SearchTracksHandler;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Transport\TransportInterface;

function testJpegBytes(int $width = 600, int $height = 400): string
{
    $path = sys_get_temp_dir().'/cover-fixture-'.uniqid().'.jpg';
    Process::run([
        'ffmpeg', '-nostdin', '-v', 'error', '-y',
        '-f', 'lavfi', '-i', "color=c=purple:s={$width}x{$height}",
        '-frames:v', '1', $path,
    ])->throw();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $bytes;
}

it('picks the largest SoundCloud artwork URL and rejects foreign hosts', function () {
    $service = new SoundcloudCoverService;

    expect($service->bestUrl([
        ['url' => 'https://i1.sndcdn.com/artworks-a-t300x300.jpg', 'width' => 300],
        ['url' => 'https://i1.sndcdn.com/artworks-a-t500x500.jpg', 'width' => 500],
        ['url' => 'https://i1.sndcdn.com/artworks-a-original.jpg', 'width' => null],
        ['url' => 'https://example.com/artworks-a-original.jpg', 'width' => 2000],
    ]))->toBe('https://i1.sndcdn.com/artworks-a-original.jpg')
        ->and($service->bestUrl([]))->toBeNull();
});

it('prepares a Telegram compatible cover thumbnail', function () {
    $service = new SoundcloudCoverService;
    $url = 'https://i1.sndcdn.com/artworks-test-t500x500.jpg';
    Http::fake([$url => Http::response(testJpegBytes(), 200, ['Content-Type' => 'image/jpeg'])]);
    $path = null;

    try {
        $path = $service->prepare($url);
        expect($path)->toBeString()->and(is_file((string) $path))->toBeTrue();
        [$width, $height] = getimagesize((string) $path);
        expect($width)->toBe(320)
            ->and($height)->toBe(320)
            ->and(filesize((string) $path))->toBeLessThanOrEqual(200_000);
    } finally {
        if (is_string($path) && is_file($path)) {
            unlink($path);
        }
    }
});

it('does not fetch non-SoundCloud cover URLs', function () {
    Http::fake();
    $service = new SoundcloudCoverService;

    expect($service->prepare('https://example.com/cover.jpg'))->toBeNull();
    expect($service->bestUrl([['url' => 'https://example.com/cover.jpg', 'width' => 500]]))->toBeNull();
    Http::assertNothingSent();
});

it('returns uncached SoundCloud search results as cover articles without audio previews', function () {
    $track = SoundcloudTrackInfoData::from([
        'id' => 321,
        'uploader' => 'Artist',
        'title' => 'Track title',
        'webpage_url' => 'https://soundcloud.com/artist/track',
        'page_url' => 'https://soundcloud.com/artist/track',
        'thumbnails' => [['url' => 'https://i1.sndcdn.com/artworks-track-original.jpg', 'width' => null, 'height' => null]],
    ]);

    $result = SearchTracksHandler::resolveInlineQueryResultSoundcloud($track)->toRequestArray();

    expect($result['type'])->toBe('article')
        ->and($result['id'])->toBe('soundcloud_search_tracks_321')
        ->and($result['title'])->toBe('Track title')
        ->and($result['description'])->toBe('Artist')
        ->and($result['thumbnail_url'])->toBe('https://i1.sndcdn.com/artworks-track-original.jpg')
        ->and($result)->not->toHaveKey('audio_url');
});

it('uploads a prepared cover thumbnail together with a SoundCloud track', function () {
    $path = tempnam(sys_get_temp_dir(), 'soundcloud-upload-');
    file_put_contents($path, 'audio');
    config(['services.telegram.storage_chat_id' => 123]);
    $coverUrl = 'https://i1.sndcdn.com/artworks-track-original.jpg';
    Http::fake([$coverUrl => Http::response(testJpegBytes(), 200, ['Content-Type' => 'image/jpeg'])]);
    $metadata = SoundcloudTrackInfoData::from([
        'id' => 1, 'uploader' => 'Artist', 'uploader_id' => 2, 'timestamp' => time(),
        'title' => 'Track', 'track' => 'Track', 'description' => null, 'duration' => 30,
        'thumbnails' => [['url' => $coverUrl, 'width' => null, 'height' => null]],
        'genres' => [], 'tags' => [], 'artists' => [], 'formats' => [],
        'page_url' => 'https://soundcloud.com/test/track',
    ]);

    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('postWithFiles')->once()->withArgs(function ($url, $data, $files) {
        expect($url)->toEndWith('/sendAudio');
        expect(array_keys($files))->toContain('audio', 'thumbnail');
        expect(file_get_contents($files['audio']->pathOrResource))->toBe('audio');
        expect(file_get_contents($files['thumbnail']->pathOrResource))->toStartWith("\xFF\xD8");

        return true;
    })->andThrow(new RuntimeException('upload intercepted before persistence'));
    SpiritBox::swap(new TelegramBotApi('test-token', transport: $transport));

    try {
        expect(fn () => SoundcloudTrack::createFrom($path, $metadata))
            ->toThrow(RuntimeException::class, 'upload intercepted before persistence');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});
