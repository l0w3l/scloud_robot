<?php

namespace App\Jobs\Telegram\Soundcloud;

use App\Data\YtDlp\EventData;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\SoundcloudTrack;
use App\Services\Telegram\TelegramServiceInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\Update\Update;

class UploadSoundcloudPlaylistTrackJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly Update $context,
        public readonly string $trackUrl,
        public readonly string $trackTitle,
        public readonly string $playlistTitle,
        public readonly int $position,
        public readonly int $total,
        public readonly int $chatId,
        public readonly int $statusMessageId,
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function () {
            $this->applyUserLocale();
            $prefix = __('telegram.soundcloud.playlist.progress', [
                'title' => $this->playlistTitle,
                'current' => $this->position,
                'total' => $this->total,
                'track' => $this->trackTitle,
            ]);
            $updateStatus = function (string $state) use ($prefix): void {
                try {
                    SpiritBox::editMessageText(
                        text: $prefix.' · '.$state,
                        chatId: $this->chatId,
                        messageId: $this->statusMessageId,
                    );
                } catch (\Throwable $e) {
                    Log::debug('SoundCloud playlist track status update failed', ['error' => $e->getMessage()]);
                }
            };

            $lock = Cache::lock('soundcloud:'.sha1($this->trackUrl), 1050);
            if (! $lock->get()) {
                $updateStatus(__('telegram.common.busy'));

                return;
            }

            try {
                $telegramService = app()->make(TelegramServiceInterface::class);
                $updateStatus(__('telegram.soundcloud.playlist.track.metadata'));

                try {
                    $metadata = $telegramService->collectSoundcloudMetadata($this->trackUrl);
                } catch (ProtectedMediaException) {
                    $updateStatus(__('telegram.soundcloud.playlist.track.protected'));

                    return;
                } catch (TooLargeFileForDownloadException) {
                    $updateStatus(__('telegram.soundcloud.playlist.track.error_large'));

                    return;
                } catch (\Throwable $e) {
                    report($e);
                    $updateStatus(__('telegram.soundcloud.playlist.track.error'));

                    return;
                }

                if (($trackInfo = SoundcloudTrack::whereSoundcloudId($metadata->soundcloud_id)->first()) && $trackInfo->file_id !== null) {
                    $sent = $trackInfo->send(reply: false);
                    if (! $sent instanceof FailResult) {
                        $updateStatus(__('telegram.soundcloud.playlist.track.done'));

                        return;
                    }
                    $trackInfo->update(['file_id' => null]);
                }

                $updateStatus(__('telegram.soundcloud.playlist.track.download'));
                $lastProgressAt = 0.0;
                $track = $telegramService->downloadSoundcloudTrack($this->trackUrl, $metadata, function (EventData $event) use (&$lastProgressAt, $updateStatus): void {
                    $now = microtime(true);
                    if ($event->type === 'download_progress') {
                        if ($now - $lastProgressAt < 2.0) {
                            return;
                        }
                        $lastProgressAt = $now;
                        $updateStatus(__('telegram.soundcloud.playlist.track.download').($event->meta['percent_str'] ?? ''));
                    } elseif ($event->service === 'ExtractAudio') {
                        $updateStatus(__('telegram.soundcloud.playlist.track.extract'));
                    } elseif ($event->service === 'Metadata') {
                        $updateStatus(__('telegram.soundcloud.playlist.track.metadata_write'));
                    }
                });

                $sent = $track->send(reply: false);
                if ($sent instanceof FailResult) {
                    Log::warning('SoundCloud playlist track send failed', [
                        'track_id' => $track->id,
                        'description' => $sent->description ?? null,
                    ]);
                }
                $updateStatus(__('telegram.soundcloud.playlist.track.done'));
            } catch (ProtectedMediaException) {
                $updateStatus(__('telegram.soundcloud.playlist.track.protected'));
            } catch (\Throwable $e) {
                report($e);
                $updateStatus(__('telegram.soundcloud.playlist.track.error'));
            } finally {
                $lock->release();
            }
        });
    }

    private function applyUserLocale(): void
    {
        try {
            $user = Auth::guard('telegram')->user();
            if ($user !== null) {
                app()->setLocale($user->language_code ?: 'en');
            }
        } catch (\Throwable) {
        }
    }
}
