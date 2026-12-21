<?php

namespace App\Jobs\Telegram\Tiktok;

use App\Services\Telegram\InlineDownloadStatus;
use App\Services\Telegram\TiktokInlineService;
use App\Services\YtDlp\Tiktok\TiktokService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\InputMediaVideo;
use Phptg\BotApi\Type\Update\Update;
use RuntimeException;

class UploadTiktokJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public Update $context, public string $url) {}

    public function handle(TiktokService $service): void
    {
        Extrasense::imaginate($this->context, function () use ($service) {
            $inlineId = $this->context->chosenInlineResult?->inlineMessageId;
            if ($this->context->chosenInlineResult !== null && $inlineId === null) {
                return;
            }
            $lock = Cache::lock('tiktok:'.hash('sha256', $this->url), 1050);
            if (! $lock->get()) {
                try {
                    if ($inlineId !== null) {
                        app(InlineDownloadStatus::class)->update($inlineId, __('telegram.common.busy'), TiktokInlineService::keyboard($this->url));
                    } else {
                        SpiritBox::replyMessage(text: __('telegram.common.busy'));
                    }
                } catch (\Throwable) {
                }

                return;
            }

            $directory = storage_path('app/tiktok/'.Str::uuid());
            try {
                $fileId = $inlineId === null ? null : Cache::get(TiktokInlineService::cacheKey($this->url));
                if (! is_string($fileId) || $fileId === '') {
                    if ($inlineId !== null && ! config('services.telegram.storage_chat_id')) {
                        throw new RuntimeException('Configure TELEPATH_STORAGE_CHAT_ID for TikTok inline uploads.');
                    }
                    File::ensureDirectoryExists($directory);
                    $path = $service->download($this->url, $directory);
                    $message = SpiritBox::sendVideo(
                        video: new InputFile($path),
                        chatId: $inlineId === null ? null : config('services.telegram.storage_chat_id'),
                        supportsStreaming: true,
                    );
                    if ($message instanceof FailResult) {
                        throw new RuntimeException('Telegram rejected the TikTok upload.');
                    }
                    if ($inlineId === null) {
                        return;
                    }
                    $fileId = $message->video?->fileId;
                    if (! is_string($fileId) || $fileId === '') {
                        throw new RuntimeException('Telegram did not return a TikTok video file_id.');
                    }
                    Cache::put(TiktokInlineService::cacheKey($this->url), $fileId, now()->addDays(7));
                }
                $result = SpiritBox::editMessageMedia(
                    media: new InputMediaVideo($fileId, supportsStreaming: true),
                    inlineMessageId: $inlineId,
                    replyMarkup: TiktokInlineService::keyboard($this->url),
                );
                if ($result instanceof FailResult && ! str_contains($result->description ?? '', 'message is not modified')) {
                    throw new RuntimeException('Telegram rejected the TikTok inline replacement.');
                }
            } catch (\Throwable $e) {
                report($e);
                if ($inlineId !== null) {
                    app(InlineDownloadStatus::class)->update($inlineId, __('telegram.tiktok.error'), TiktokInlineService::keyboard($this->url));
                } else {
                    SpiritBox::replyMessage(text: __('telegram.tiktok.error'));
                }
            } finally {
                File::deleteDirectory($directory);
                $lock->release();
            }
        });
    }
}
