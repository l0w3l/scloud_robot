<?php

namespace App\Jobs\Telegram\Youtube;

use App\Data\YtDlp\EventData;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\YoutubeVideoFormat;
use App\Services\Redis\RedisServiceInterface;
use App\Services\Telegram\InlineDownloadStatus;
use App\Services\YtDlp\YtDlpServiceFactory;
use App\Telegram\Keyboards\Inline\Soundcloud\Track\TrackInlineKeyboardFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\InputMediaAudio;
use Phptg\BotApi\Type\InputMediaVideo;
use Phptg\BotApi\Type\Update\Update;
use RuntimeException;

class UploadVideoAsInlineJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public Update $context,
        public YoutubeVideoFormat $youtubeVideoFormat,
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function () {
            $this->applyUserLocale();
            $chosenResult = Extrasense::update()->chosenInlineResult;
            $inlineId = $chosenResult?->inlineMessageId;
            if ($inlineId === null) {
                return;
            }
            $formatId = $this->youtubeVideoFormat->id;
            $lock = Cache::lock('youtube:inline-format:'.((string) $formatId), 1050);
            if (! $lock->get()) {
                try {
                    app(InlineDownloadStatus::class)->update($inlineId, __('telegram.common.busy'));
                } catch (\Throwable) {
                }

                return;
            }

            $path = null;
            try {
                if ($this->youtubeVideoFormat->exists) {
                    $fresh = YoutubeVideoFormat::with('video')->find($this->youtubeVideoFormat->id);
                    if ($fresh?->file_id !== null) {
                        $result = SpiritBox::editMessageMedia(
                            media: $fresh->resolution === 'audio only'
                                ? new InputMediaAudio($fresh->file_id)
                                : new InputMediaVideo($fresh->file_id, supportsStreaming: true),
                            inlineMessageId: $inlineId,
                            replyMarkup: (new TrackInlineKeyboardFactory)->make([
                                'song_url' => $fresh->video->url(),
                                'cover_url' => $fresh->video->thumbnail ?? $fresh->video->url(),
                            ])->build(),
                        );
                        if (! $result instanceof FailResult || str_contains($result->description ?? '', 'message is not modified')) {
                            return;
                        }
                        $fresh->update(['file_id' => null]);
                    }
                }

                $storageChatId = config('services.telegram.storage_chat_id');
                if (! $storageChatId) {
                    throw new RuntimeException('Configure TELEPATH_STORAGE_CHAT_ID for YouTube inline uploads.');
                }

                $ytDlpServiceFactory = app()->make(YtDlpServiceFactory::class);
                $downloadThrottle = app()->make(RedisServiceInterface::class)->simpleThrottle('download_progress_'.$this->youtubeVideoFormat->video->youtube_id, 2);

                if ($this->youtubeVideoFormat->resolution === 'audio only') {
                    $youtubeService = $ytDlpServiceFactory->youtubeMusic();
                } else {
                    $youtubeService = $ytDlpServiceFactory->youtube();
                }

                $youtubeService->download(
                    "https://youtu.be/{$this->youtubeVideoFormat->video->youtube_id}",
                    callback: function (EventData $eventData) use ($downloadThrottle, $inlineId) {
                        try {
                            if ($eventData->type === 'download_progress') {
                                $downloadThrottle(fn () => SpiritBox::editMessageCaption(
                                    inlineMessageId: $inlineId,
                                    caption: __('telegram.youtube.handlers.link.download').($eventData->meta['percent_str'] ?? ''),
                                ));
                            } elseif ($eventData->service === 'Merger') {
                                $downloadThrottle(fn () => SpiritBox::editMessageCaption(
                                    inlineMessageId: $inlineId,
                                    caption: __('telegram.youtube.handlers.link.extract'),
                                ));
                            }
                        } catch (\Throwable $e) {
                            Log::debug('YouTube inline progress update failed', ['error' => $e->getMessage()]);
                        }
                    },
                    format: $this->youtubeVideoFormat->format_id
                );

                $path = $this->youtubeVideoFormat->path();
                if (filesize($path) > config('ytdlp.max_bytes')) {
                    throw new TooLargeFileForDownloadException;
                }
                if ($this->youtubeVideoFormat->resolution === 'audio only') {
                    $message = SpiritBox::sendAudio(
                        chatId: $storageChatId,
                        audio: new InputFile($path),
                        caption: '@'.Extrasense::profile()->username,
                        duration: $this->youtubeVideoFormat->video->duration,
                        thumbnail: null,
                    );
                    if ($message instanceof FailResult) {
                        throw new RuntimeException('Telegram rejected the YouTube audio upload: '.($message->description ?? 'unknown error'));
                    }
                    $fileId = $message->audio?->fileId;
                    if (! is_string($fileId) || $fileId === '') {
                        throw new RuntimeException('Telegram did not return a YouTube audio file_id.');
                    }
                    $this->youtubeVideoFormat->update(['file_id' => $fileId]);

                    $result = SpiritBox::editMessageMedia(
                        media: new InputMediaAudio($fileId),
                        inlineMessageId: $inlineId,
                        replyMarkup: (new TrackInlineKeyboardFactory)->make([
                            'song_url' => $this->youtubeVideoFormat->video->url(),
                            'cover_url' => $this->youtubeVideoFormat->video->thumbnail ?? $this->youtubeVideoFormat->video->url(),
                        ])->build(),
                    );
                } else {
                    $message = SpiritBox::sendVideo(
                        chatId: $storageChatId,
                        video: new InputFile($path),
                        duration: $this->youtubeVideoFormat->video->duration,
                        width: $this->youtubeVideoFormat->width,
                        height: $this->youtubeVideoFormat->height,
                        thumbnail: null,
                        caption: '@'.Extrasense::profile()->username,
                    );
                    if ($message instanceof FailResult) {
                        throw new RuntimeException('Telegram rejected the YouTube video upload: '.($message->description ?? 'unknown error'));
                    }
                    $fileId = $message->video?->fileId;
                    if (! is_string($fileId) || $fileId === '') {
                        throw new RuntimeException('Telegram did not return a YouTube video file_id.');
                    }
                    $this->youtubeVideoFormat->update(['file_id' => $fileId]);

                    $result = SpiritBox::editMessageMedia(
                        media: new InputMediaVideo($fileId, supportsStreaming: true),
                        inlineMessageId: $inlineId,
                        replyMarkup: (new TrackInlineKeyboardFactory)->make([
                            'song_url' => $this->youtubeVideoFormat->video->url(),
                            'cover_url' => $this->youtubeVideoFormat->video->thumbnail ?? $this->youtubeVideoFormat->video->url(),
                        ])->build(),
                    );
                }
                if ($result instanceof FailResult && ! str_contains($result->description ?? '', 'message is not modified')) {
                    throw new RuntimeException('Telegram rejected the YouTube inline replacement: '.($result->description ?? 'unknown error'));
                }
            } catch (\Throwable $e) {
                report($e);
                try {
                    app(InlineDownloadStatus::class)->update($inlineId, __('telegram.youtube.handlers.link.error'));
                } catch (\Throwable $statusException) {
                    Log::debug('YouTube inline error status failed', ['error' => $statusException->getMessage()]);
                }
            } finally {
                if (is_string($path) && is_file($path)) {
                    File::delete($path);
                }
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
