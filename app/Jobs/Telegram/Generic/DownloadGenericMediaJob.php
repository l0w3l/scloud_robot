<?php

declare(strict_types=1);

namespace App\Jobs\Telegram\Generic;

use App\Data\YtDlp\EventData;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\GenericMediaFormat;
use App\Services\Media\GenericMediaDelivery;
use App\Services\YtDlp\Generic\GenericMediaService;
use App\Telegram\Keyboards\Inline\Generic\GenericMediaKeyboardFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\Update\Update;
use RuntimeException;

class DownloadGenericMediaJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public Update $context,
        public GenericMediaFormat $format,
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function (): void {
            $this->applyUserLocale();
            $formatId = $this->format->id;
            $message = Extrasense::message();
            $chatId = $message->chat->id;
            $messageId = $message->messageId;
            $delivery = app(GenericMediaDelivery::class);
            $keyboardFactory = app(GenericMediaKeyboardFactory::class);

            $updateStatus = function (string $text) use ($chatId, $messageId): void {
                try {
                    SpiritBox::editMessageText(text: $text, chatId: $chatId, messageId: $messageId);
                } catch (\Throwable $e) {
                    Log::debug('Generic download status update failed', ['error' => $e->getMessage()]);
                }
            };

            $lock = Cache::lock('generic:download:'.$formatId, 1050);
            if (! $lock->get()) {
                $updateStatus(__('telegram.common.busy'));

                return;
            }

            $directory = storage_path('app/generic/'.Str::uuid());

            try {
                $format = GenericMediaFormat::with('media')->find($formatId);
                if ($format === null) {
                    return;
                }

                $keyboard = $keyboardFactory->sourceKeyboard($format->media->displayUrl());
                if ($format->file_id !== null) {
                    $sent = $delivery->sendCached($format->media, $format, $chatId, $keyboard);
                    if (! $sent instanceof FailResult) {
                        $this->deleteStatus($chatId, $messageId);

                        return;
                    }
                    // A stale file_id should not permanently block downloading a fresh copy.
                    $format->update(['file_id' => null]);
                }

                $updateStatus(__('telegram.generic.status.download'));
                File::ensureDirectoryExists($directory);
                $lastProgressAt = 0.0;
                $service = app(GenericMediaService::class);
                $downloaded = $service->download(
                    $format->media,
                    $format->toFormatData(),
                    $directory,
                    function (EventData $event) use (&$lastProgressAt, $updateStatus): void {
                        if ($event->type !== 'download_progress') {
                            return;
                        }
                        $now = microtime(true);
                        if ($now - $lastProgressAt < 2.0) {
                            return;
                        }
                        $lastProgressAt = $now;
                        $percent = $event->meta['percent_str'] ?? null;
                        $updateStatus(__('telegram.generic.status.download').(is_string($percent) ? ' '.$percent : ''));
                    },
                );

                $sent = $delivery->sendToChat($format->media, $format, $downloaded, $chatId, $keyboard);
                if ($sent instanceof FailResult) {
                    throw new RuntimeException('Telegram rejected the media upload: '.($sent->description ?? 'unknown error'));
                }
                $fileId = $delivery->fileId($sent, $downloaded->kind);
                if ($fileId === null || $fileId === '') {
                    throw new RuntimeException('Telegram did not return a media file_id.');
                }
                $format->update(['file_id' => $fileId]);
                $this->deleteStatus($chatId, $messageId);
            } catch (TooLargeFileForDownloadException) {
                $updateStatus(__('telegram.generic.error_large'));
            } catch (\Throwable $e) {
                report($e);
                $updateStatus(__('telegram.generic.error'));
            } finally {
                File::deleteDirectory($directory);
                $lock->release();
            }
        });
    }

    private function deleteStatus(int|string $chatId, int $messageId): void
    {
        try {
            SpiritBox::deleteMessage($chatId, $messageId);
        } catch (\Throwable $e) {
            Log::debug('Generic status message cleanup failed', ['error' => $e->getMessage()]);
        }
    }

    private function applyUserLocale(): void
    {
        try {
            $user = Auth::guard('telegram')->user();
            if ($user !== null) {
                app()->setLocale($user->language_code ?: 'en');
            }
        } catch (\Throwable) {
            // Keep the default locale when the update context has no persisted user yet.
        }
    }
}
