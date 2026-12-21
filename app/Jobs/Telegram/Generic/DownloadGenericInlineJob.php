<?php

declare(strict_types=1);

namespace App\Jobs\Telegram\Generic;

use App\Data\YtDlp\EventData;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Services\Media\GenericMediaDelivery;
use App\Services\Media\MediaUrlValidator;
use App\Services\Telegram\InlineDownloadStatus;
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
use Phptg\BotApi\Type\InlineKeyboardMarkup;
use Phptg\BotApi\Type\Update\Update;
use RuntimeException;

class DownloadGenericInlineJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public Update $context,
        public string $url,
        public string $mode = 'video',
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function (): void {
            $this->applyUserLocale();
            $chosen = Extrasense::update()->chosenInlineResult;
            $inlineId = $chosen?->inlineMessageId;
            if ($inlineId === null) {
                return;
            }

            $status = app(InlineDownloadStatus::class);
            $keyboardFactory = app(GenericMediaKeyboardFactory::class);
            $sourceKeyboard = $keyboardFactory->sourceKeyboard($this->url);
            $safeStatus = function (string $text, ?InlineKeyboardMarkup $markup = null) use ($status, $inlineId): void {
                try {
                    $status->update($inlineId, $text, $markup);
                } catch (\Throwable $e) {
                    Log::debug('Generic inline status update failed', ['error' => $e->getMessage()]);
                }
            };

            $lock = Cache::lock('generic:inline:'.sha1($this->url.'|'.$this->mode.'|'.$inlineId), 1050);
            if (! $lock->get()) {
                $safeStatus(__('telegram.common.busy'), $sourceKeyboard);

                return;
            }

            $directory = storage_path('app/generic/'.Str::uuid());

            try {
                $validator = app(MediaUrlValidator::class);
                $validator->assertSafe($this->url);
                $safeStatus(__('telegram.generic.status.metadata'));

                $service = app(GenericMediaService::class);
                $delivery = app(GenericMediaDelivery::class);

                $cached = $service->cachedFormat($this->url, $this->mode);
                if ($cached !== null) {
                    $cached->load('media');
                    if ($this->tryReplaceInlineMedia($inlineId, $cached->kind, $cached->file_id, $sourceKeyboard, $delivery)) {
                        return;
                    }
                    $cached->update(['file_id' => null]);
                }

                $metadata = $service->extract($this->url);
                $formatData = $service->chooseFormat($metadata, $this->mode);
                $media = $service->persist($metadata);
                $format = $service->formatModel($media, $formatData);
                $format->refresh()->load('media');

                if ($format->file_id !== null) {
                    if ($this->tryReplaceInlineMedia($inlineId, $format->kind, $format->file_id, $sourceKeyboard, $delivery)) {
                        return;
                    }
                    $format->update(['file_id' => null]);
                }

                $safeStatus(__('telegram.generic.status.download'));
                File::ensureDirectoryExists($directory);
                $lastProgressAt = 0.0;
                $downloaded = $service->download(
                    $media,
                    $format->toFormatData(),
                    $directory,
                    function (EventData $event) use (&$lastProgressAt, $safeStatus): void {
                        if ($event->type !== 'download_progress') {
                            return;
                        }
                        $now = microtime(true);
                        if ($now - $lastProgressAt < 2.0) {
                            return;
                        }
                        $lastProgressAt = $now;
                        $percent = $event->meta['percent_str'] ?? null;
                        $safeStatus(__('telegram.generic.status.download').(is_string($percent) ? ' '.$percent : ''));
                    },
                );

                $storageChatId = config('services.telegram.storage_chat_id');
                if (! $storageChatId) {
                    throw new RuntimeException('Configure TELEPATH_STORAGE_CHAT_ID for inline media uploads.');
                }

                $upload = $delivery->sendToChat($media, $format, $downloaded, $storageChatId, $sourceKeyboard);
                if ($upload instanceof FailResult) {
                    throw new RuntimeException('Telegram rejected the inline media upload: '.($upload->description ?? 'unknown error'));
                }
                $fileId = $delivery->fileId($upload, $downloaded->kind);
                if ($fileId === null || $fileId === '') {
                    throw new RuntimeException('Telegram did not return a media file_id.');
                }
                $format->update(['file_id' => $fileId]);
                $this->replaceInlineMedia($inlineId, $format->kind, $fileId, $sourceKeyboard, $delivery);
            } catch (TooLargeFileForDownloadException) {
                $safeStatus(__('telegram.generic.error_large'), $sourceKeyboard);
            } catch (\Throwable $e) {
                report($e);
                $safeStatus(__('telegram.generic.error'), $sourceKeyboard);
            } finally {
                File::deleteDirectory($directory);
                $lock->release();
            }
        });
    }

    private function replaceInlineMedia(
        string $inlineId,
        string $kind,
        ?string $fileId,
        InlineKeyboardMarkup $keyboard,
        GenericMediaDelivery $delivery,
    ): void {
        if ($fileId === null) {
            throw new RuntimeException('No Telegram file_id for inline replacement.');
        }

        if (! $this->tryReplaceInlineMedia($inlineId, $kind, $fileId, $keyboard, $delivery)) {
            throw new RuntimeException('Telegram rejected the inline media replacement.');
        }
    }

    private function tryReplaceInlineMedia(
        string $inlineId,
        string $kind,
        ?string $fileId,
        InlineKeyboardMarkup $keyboard,
        GenericMediaDelivery $delivery,
    ): bool {
        if ($fileId === null || $fileId === '') {
            return false;
        }

        try {
            $result = SpiritBox::editMessageMedia(
                media: $delivery->inputMedia($kind, $fileId),
                inlineMessageId: $inlineId,
                replyMarkup: $keyboard,
            );
        } catch (\Throwable) {
            return false;
        }

        if ($result instanceof FailResult) {
            return str_contains($result->description ?? '', 'message is not modified');
        }

        return true;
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
