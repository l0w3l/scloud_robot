<?php

namespace App\Jobs\Telegram\Youtube;

use App\Data\YtDlp\EventData;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\YoutubeVideoFormat;
use App\Services\Redis\RedisServiceInterface;
use App\Services\YtDlp\YtDlpServiceFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\Update\Update;
use RuntimeException;

class UploadVideoJob implements ShouldQueue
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
            $formatId = $this->youtubeVideoFormat->id;
            $lock = Cache::lock('youtube:format:'.((string) $formatId), 1050);
            if (! $lock->get()) {
                try {
                    SpiritBox::editMessageText(text: __('telegram.common.busy'));
                } catch (\Throwable) {
                }

                return;
            }

            $path = null;
            try {
                if ($this->youtubeVideoFormat->exists) {
                    $fresh = YoutubeVideoFormat::with('video')->find($this->youtubeVideoFormat->id);
                    if ($fresh?->file_id !== null) {
                        $sent = $fresh->send();
                        if (! $sent instanceof FailResult) {
                            try {
                                SpiritBox::deleteMessage();
                            } catch (\Throwable) {
                            }

                            return;
                        }
                        $fresh->update(['file_id' => null]);
                    }
                }

                $message = Extrasense::message();
                $ytDlpServiceFactory = app()->make(YtDlpServiceFactory::class);
                $downloadThrottle = app()->make(RedisServiceInterface::class)->simpleThrottle('download_progress_'.$this->youtubeVideoFormat->video->youtube_id, 2);

                if ($this->youtubeVideoFormat->resolution === 'audio only') {
                    $youtubeService = $ytDlpServiceFactory->youtubeMusic();
                } else {
                    $youtubeService = $ytDlpServiceFactory->youtube();
                }

                $youtubeService->download(
                    "https://youtu.be/{$this->youtubeVideoFormat->video->youtube_id}",
                    callback: function (EventData $eventData) use ($downloadThrottle, $message) {
                        try {
                            if ($eventData->type === 'download_progress') {
                                $downloadThrottle(fn () => SpiritBox::editMessageText(
                                    messageId: $message->messageId,
                                    text: __('telegram.youtube.handlers.link.download').($eventData->meta['percent_str'] ?? ''),
                                ));
                            } elseif ($eventData->service === 'Merger') {
                                $downloadThrottle(fn () => SpiritBox::editMessageText(
                                    messageId: $message->messageId,
                                    text: __('telegram.youtube.handlers.link.extract'),
                                ));
                            }
                        } catch (\Throwable $e) {
                            logger()->debug('YouTube progress update failed', ['error' => $e->getMessage()]);
                        }
                    },
                    format: $this->youtubeVideoFormat->format_id
                );

                $path = $this->youtubeVideoFormat->path();
                if (filesize($path) > config('ytdlp.max_bytes')) {
                    throw new TooLargeFileForDownloadException;
                }
                if ($this->youtubeVideoFormat->resolution === 'audio only') {
                    $sent = SpiritBox::sendAudio(
                        audio: new InputFile($path),
                        caption: '@'.Extrasense::profile()->username,
                        duration: $this->youtubeVideoFormat->video->duration,
                        thumbnail: null,
                    );
                } else {
                    $sent = SpiritBox::sendVideo(
                        video: new InputFile($path),
                        duration: $this->youtubeVideoFormat->video->duration,
                        width: $this->youtubeVideoFormat->width,
                        height: $this->youtubeVideoFormat->height,
                        thumbnail: null,
                        caption: '@'.Extrasense::profile()->username,
                    );
                }
                if ($sent instanceof FailResult) {
                    throw new RuntimeException('Telegram rejected the YouTube upload: '.($sent->description ?? 'unknown error'));
                }

                try {
                    SpiritBox::deleteMessage();
                } catch (\Throwable $e) {
                    logger()->debug('YouTube status message cleanup failed', ['error' => $e->getMessage()]);
                }

                $this->youtubeVideoFormat->update(['file_id' => $sent->video->fileId ?? $sent->audio->fileId]);
            } catch (\Throwable $e) {
                report($e);
                try {
                    SpiritBox::editMessageText(text: __('telegram.youtube.handlers.link.error'));
                } catch (\Throwable) {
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
