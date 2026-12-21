<?php

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Jobs\Telegram\Soundcloud\UploadTrackAsInlineJob;
use App\Jobs\Telegram\Tiktok\UploadTiktokJob;
use App\Jobs\Telegram\Youtube\UploadVideoJob;
use App\Models\SoundcloudTrack;
use App\Models\User;
use App\Models\YoutubeVideo;
use App\Models\YoutubeVideoFormat;
use App\Services\Redis\RedisServiceInterface;
use App\Services\Telegram\InlineDownloadStatus;
use App\Services\Telegram\TelegramServiceInterface;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use App\Services\YtDlp\Tiktok\TiktokService;
use App\Services\YtDlp\YtDlpServiceFactory;
use App\Services\YtDlp\YtDlpServiceInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Process;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\TransportInterface;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\Update\Update;

it('sends a downloaded TikTok file using the current SDK', function () {
    $update = Update::fromJson(json_encode([
        'update_id' => 50,
        'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => 123, 'type' => 'private']],
    ]));
    $service = Mockery::mock(TiktokService::class);
    $service->shouldReceive('download')->once()->andReturnUsing(function ($url, $directory) {
        file_put_contents($directory.'/video.mp4', 'video');

        return $directory.'/video.mp4';
    });
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('postWithFiles')->once()->withArgs(function ($url, $data, $files) {
        $file = array_values($files)[0];
        expect($url)->toEndWith('/sendVideo');
        expect($file)->toBeInstanceOf(InputFile::class);
        expect(file_get_contents($file->pathOrResource))->toBe('video');

        return true;
    })->andReturn(new ApiResponse(200, json_encode(['ok' => true, 'result' => [
        'message_id' => 2, 'date' => time(), 'chat' => ['id' => 123, 'type' => 'private'],
    ]])));
    SpiritBox::swap(new TelegramBotApi('test-token', transport: $transport));
    (new UploadTiktokJob($update, 'https://vm.tiktok.com/ABC/'))->handle($service);
});

it('does not send the same inline progress text twice', function () {
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('post')->once()->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test-token', transport: $transport));
    $status = new InlineDownloadStatus;
    $status->update('inline-123', 'Downloading...');
    $status->update('inline-123', 'Downloading...');
});

it('recognizes a permanent DRM rejection from yt-dlp', function () {
    Process::fake(['*' => Process::result(errorOutput: 'ERROR: [soundcloud] 825772918: This video is DRM protected', exitCode: 1)]);
    expect(fn () => (new SoundcloudService)->getInfo('https://soundcloud.com/test/drm'))
        ->toThrow(ProtectedMediaException::class);
});

it('finishes an inline job with an explanation for DRM instead of retrying', function () {
    Auth::shouldReceive('guard->user')->andReturn(new User(['language_code' => 'en']));
    $update = Update::fromJson(json_encode([
        'update_id' => 51,
        'chosen_inline_result' => [
            'result_id' => 'soundcloud_search_tracks_1', 'inline_message_id' => 'inline-drm', 'query' => 'track',
            'from' => ['id' => 123, 'is_bot' => false, 'first_name' => 'Test'],
        ],
    ]));
    $service = Mockery::mock(TelegramServiceInterface::class);
    $service->shouldReceive('collectSoundcloudMetadata')->once()->andThrow(new ProtectedMediaException('DRM protected'));
    app()->instance(TelegramServiceInterface::class, $service);
    $transport = Mockery::mock(TransportInterface::class);
    $texts = [];
    $transport->shouldReceive('post')->twice()->andReturnUsing(function ($url, $body) use (&$texts) {
        $texts[] = json_decode($body, true)['text'];

        return new ApiResponse(200, '{"ok":true,"result":true}');
    });
    SpiritBox::swap(new TelegramBotApi('test-token', transport: $transport));
    (new UploadTrackAsInlineJob($update, 'https://soundcloud.com/test/drm'))->handle();
    expect(end($texts))->toBe(__('telegram.soundcloud.protected'));
});

it('uploads YouTube media through the current SDK', function (string $kind) {
    $path = tempnam(sys_get_temp_dir(), 'youtube-upload-');
    file_put_contents($path, 'media');
    $video = new YoutubeVideo(['youtube_id' => 'abcdefghijk', 'duration' => 30]);
    $format = Mockery::mock(YoutubeVideoFormat::class)->makePartial();
    $format->setRelation('video', $video);
    $format->resolution = $kind === 'audio' ? 'audio only' : '720p';
    $format->format_id = 'test-format';
    $format->shouldReceive('path')->andReturn($path);
    $format->shouldReceive('update')->once()->with(['file_id' => 'uploaded'])->andReturn(true);
    $service = Mockery::mock(YtDlpServiceInterface::class);
    $service->shouldReceive('download')->once()->andReturn('');
    $factory = Mockery::mock(YtDlpServiceFactory::class);
    $factory->shouldReceive($kind === 'audio' ? 'youtubeMusic' : 'youtube')->once()->andReturn($service);
    app()->instance(YtDlpServiceFactory::class, $factory);
    $redis = Mockery::mock(RedisServiceInterface::class);
    $redis->shouldReceive('simpleThrottle')->andReturn(fn ($callback) => $callback());
    app()->instance(RedisServiceInterface::class, $redis);
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('postWithFiles')->once()->withArgs(function ($url, $data, $files) use ($path, $kind) {
        expect($url)->toEndWith($kind === 'audio' ? '/sendAudio' : '/sendVideo');
        expect(array_values($files)[0]->pathOrResource)->toBe($path);

        return true;
    })->andReturn(new ApiResponse(200, json_encode(['ok' => true, 'result' => [
        'message_id' => 2, 'date' => time(), 'chat' => ['id' => 123, 'type' => 'private'],
        $kind => ['file_id' => 'uploaded', 'file_unique_id' => 'unique', 'duration' => 30, 'width' => 1280, 'height' => 720],
    ]])));
    $transport->shouldReceive('post')->once()->andReturn(new ApiResponse(200, '{"ok":true,"result":true}'));
    SpiritBox::swap(new TelegramBotApi('test-token', transport: $transport));
    $update = Update::fromJson(json_encode([
        'update_id' => 52,
        'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => 123, 'type' => 'private']],
    ]));
    try {
        (new UploadVideoJob($update, $format))->handle();
    } finally {
        @unlink($path);
    }
})->with(['video', 'audio']);

it('passes a SoundCloud local file to the current SDK transport', function () {
    $path = tempnam(sys_get_temp_dir(), 'soundcloud-upload-');
    file_put_contents($path, 'audio');
    config(['services.telegram.storage_chat_id' => 123]);
    $metadata = SoundcloudTrackInfoData::from([
        'id' => 1, 'uploader' => 'Artist', 'uploader_id' => 2, 'timestamp' => time(),
        'title' => 'Track', 'track' => 'Track', 'description' => null, 'duration' => 30,
        'thumbnails' => [['url' => 'https://example.com/cover.jpg', 'width' => 300, 'height' => 300]],
        'genres' => [], 'tags' => [], 'artists' => [], 'formats' => [],
        'page_url' => 'https://soundcloud.com/test/track',
    ]);
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('postWithFiles')->once()->withArgs(function ($url, $data, $files) use ($path) {
        expect($url)->toEndWith('/sendAudio');
        expect(array_values($files)[0]->pathOrResource)->toBe($path);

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
