<?php

declare(strict_types=1);

namespace App\Jobs\Telegram\Soundcloud;

use App\Models\SoundcloudTrack;
use App\Services\Media\SoundcloudCoverService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Type\InputFile;

class RefreshSoundcloudTrackThumbnailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $trackId) {}

    public function handle(): void
    {
        $track = SoundcloudTrack::find($this->trackId);
        if ($track === null
            || $track->thumbnail_synced_at !== null
            || ! is_string($track->file_id)
            || $track->file_id === '') {
            return;
        }

        $lock = Cache::lock('soundcloud:thumb-refresh-job:'.$track->id, 120);
        if (! $lock->get()) {
            return;
        }

        $coverPath = null;
        $audioPath = null;

        try {
            $cover = app(SoundcloudCoverService::class);
            $coverUrl = $cover->bestUrl($track->thumbnails()->get());
            if ($coverUrl === null) {
                $track->update(['thumbnail_synced_at' => now()]);

                return;
            }

            $coverPath = $cover->prepare($coverUrl);
            if ($coverPath === null) {
                return;
            }

            $token = (string) config('telepath.profiles.default.token');
            if ($token === '') {
                return;
            }

            $api = new TelegramBotApi(
                token: $token,
                baseUrl: (string) config('telepath.base_uri', 'https://api.telegram.org'),
            );
            $file = $api->getFile($track->file_id);
            if ($file instanceof FailResult || $file->filePath === null) {
                Log::debug('SoundCloud thumbnail refresh: getFile failed', [
                    'track_id' => $track->id,
                    'error' => $file instanceof FailResult ? $file->description : 'missing file path',
                ]);

                return;
            }

            $response = Http::connectTimeout(5)->timeout(60)->get($api->makeFileUrl($file));
            if (! $response->successful() || $response->body() === '') {
                return;
            }

            $audioPath = storage_path('app/tmp/thumb-refresh-'.$track->id.'-'.bin2hex(random_bytes(6)).'.mp3');
            File::ensureDirectoryExists(dirname($audioPath));
            file_put_contents($audioPath, $response->body());

            $chatId = config('services.telegram.storage_chat_id');
            if (! $chatId) {
                return;
            }

            $message = $api->sendAudio(
                new InputFile($audioPath),
                $chatId,
                thumbnail: new InputFile($coverPath),
            );
            if ($message instanceof FailResult) {
                Log::debug('SoundCloud thumbnail refresh upload failed', [
                    'track_id' => $track->id,
                    'error' => $message->description,
                ]);

                return;
            }

            $fileId = $message->audio?->fileId;
            if (! is_string($fileId) || $fileId === '') {
                return;
            }

            $track->update([
                'file_id' => $fileId,
                'thumbnail_synced_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::debug('SoundCloud thumbnail refresh failed', [
                'track_id' => $track->id,
                'error' => $e->getMessage(),
            ]);
        } finally {
            if ($coverPath !== null && is_file($coverPath)) {
                File::delete($coverPath);
            }
            if ($audioPath !== null && is_file($audioPath)) {
                File::delete($audioPath);
            }
            $lock->release();
        }
    }
}
