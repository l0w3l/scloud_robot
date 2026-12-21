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

class UploadTrackJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly Update $context,
        public readonly string $trackUrl
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function () {
            $this->applyUserLocale();
            $lock = Cache::lock('soundcloud:'.sha1($this->trackUrl), 1050);
            if (! $lock->get()) {
                try {
                    SpiritBox::replyMessage(__('telegram.common.busy'));
                } catch (\Throwable) {
                }

                return;
            }

            $telegramService = app()->make(TelegramServiceInterface::class);
            $updateStatus = static function (string $text): void {};

            try {
                $message = SpiritBox::replyMessage(__('telegram.soundcloud.handlers.link.metadata'));
                if ($message instanceof FailResult) {
                    return;
                }
                $chatId = $message->chat->id;
                $messageId = $message->messageId;
                $updateStatus = function (string $text) use ($chatId, $messageId): void {
                    try {
                        SpiritBox::editMessageText(text: $text, chatId: $chatId, messageId: $messageId);
                    } catch (\Throwable $e) {
                        Log::debug('SoundCloud status update failed', ['error' => $e->getMessage()]);
                    }
                };

                try {
                    $metadata = $telegramService->collectSoundcloudMetadata($this->trackUrl);
                } catch (ProtectedMediaException) {
                    $updateStatus(__('telegram.soundcloud.protected'));

                    return;
                } catch (TooLargeFileForDownloadException) {
                    $updateStatus(__('telegram.soundcloud.handlers.link.error_large'));

                    return;
                } catch (\Throwable $e) {
                    report($e);
                    $updateStatus(__('telegram.soundcloud.handlers.link.error_large'));

                    return;
                }

                if (($trackInfo = SoundcloudTrack::whereSoundcloudId($metadata->soundcloud_id)->first()) && $trackInfo->file_id !== null) {
                    $sent = $trackInfo->send();
                    if (! $sent instanceof FailResult) {
                        try {
                            SpiritBox::deleteMessage($chatId, $messageId);
                        } catch (\Throwable) {
                        }

                        return;
                    }
                    $trackInfo->update(['file_id' => null]);
                }

                $updateStatus(__('telegram.soundcloud.handlers.link.download'));
                $lastProgressAt = 0.0;
                $track = $telegramService->downloadSoundcloudTrack($this->trackUrl, $metadata, function (EventData $event) use (&$lastProgressAt, $updateStatus): void {
                    $now = microtime(true);
                    if ($event->type === 'download_progress') {
                        if ($now - $lastProgressAt < 2.0) {
                            return;
                        }
                        $lastProgressAt = $now;
                        $updateStatus(__('telegram.soundcloud.handlers.link.download').($event->meta['percent_str'] ?? ''));
                    } elseif ($event->service === 'ExtractAudio') {
                        $updateStatus(__('telegram.soundcloud.handlers.link.extract'));
                    } elseif ($event->service === 'Metadata') {
                        $updateStatus(__('telegram.soundcloud.handlers.link.thumnail'));
                    }
                });

                $track->send();
                try {
                    SpiritBox::deleteMessage($chatId, $messageId);
                } catch (\Throwable $e) {
                    Log::debug('SoundCloud status message cleanup failed', ['error' => $e->getMessage()]);
                }
            } catch (ProtectedMediaException) {
                $updateStatus(__('telegram.soundcloud.protected'));
            } catch (\Throwable $e) {
                report($e);
                $updateStatus(__('telegram.soundcloud.handlers.link.error'));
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
