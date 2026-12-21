<?php

namespace App\Jobs\Telegram\Soundcloud;

use App\Data\YtDlp\EventData;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\SoundcloudTrack;
use App\Services\Telegram\InlineDownloadStatus;
use App\Services\Telegram\TelegramServiceInterface;
use App\Telegram\Keyboards\Inline\Soundcloud\Track\TrackInlineKeyboardFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InputMediaAudio;
use Phptg\BotApi\Type\Update\Update;

class UploadTrackAsInlineJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public Update $context,
        public readonly string $trackUrl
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

            $telegramService = app()->make(TelegramServiceInterface::class);
            $status = app(InlineDownloadStatus::class);
            $safeStatus = function (string $text) use ($status, $inlineId): void {
                try {
                    $status->update($inlineId, $text);
                } catch (\Throwable $e) {
                    Log::debug('SoundCloud inline status update failed', ['error' => $e->getMessage()]);
                }
            };

            $lock = Cache::lock('soundcloud:'.sha1($this->trackUrl), 1050);
            if (! $lock->get()) {
                $safeStatus(__('telegram.common.busy'));

                return;
            }

            try {
                $safeStatus(__('telegram.soundcloud.inline.chosen.metadata'));
                try {
                    $metadata = $telegramService->collectSoundcloudMetadata($this->trackUrl);
                } catch (ProtectedMediaException) {
                    $safeStatus(__('telegram.soundcloud.protected'));

                    return;
                } catch (TooLargeFileForDownloadException) {
                    $safeStatus(__('telegram.soundcloud.inline.chosen.error'));

                    return;
                } catch (\Throwable $e) {
                    report($e);
                    $safeStatus(__('telegram.soundcloud.inline.chosen.error'));

                    return;
                }

                if (($existedTrack = SoundcloudTrack::whereSoundcloudId($metadata->soundcloud_id)->first()) && $existedTrack->file_id !== null) {
                    $result = SpiritBox::editMessageMedia(
                        inlineMessageId: $inlineId,
                        media: new InputMediaAudio($existedTrack->file_id),
                        replyMarkup: (new TrackInlineKeyboardFactory)->make([
                            'song_url' => $existedTrack->page_url,
                            'cover_url' => $existedTrack->thumbnails()->latest()->value('url') ?: $existedTrack->page_url,
                        ])->build(),
                    );
                    if (! $result instanceof FailResult || str_contains($result->description ?? '', 'message is not modified')) {
                        return;
                    }
                    $existedTrack->update(['file_id' => null]);
                }

                $safeStatus(__('telegram.soundcloud.inline.chosen.download'));
                $lastProgressAt = 0.0;
                $track = $telegramService->downloadSoundcloudTrack($this->trackUrl, $metadata, function (EventData $event) use (&$lastProgressAt, $safeStatus): void {
                    $now = microtime(true);
                    if ($event->type === 'download_progress') {
                        if ($now - $lastProgressAt < 2.0) {
                            return;
                        }
                        $lastProgressAt = $now;
                        $safeStatus(__('telegram.soundcloud.inline.chosen.download').($event->meta['percent_str'] ?? ''));
                    } elseif ($event->service === 'ExtractAudio') {
                        $safeStatus(__('telegram.soundcloud.inline.chosen.extract'));
                    } elseif ($event->service === 'Metadata') {
                        $safeStatus(__('telegram.soundcloud.inline.chosen.thumnail'));
                    }
                });

                $result = SpiritBox::editMessageMedia(
                    inlineMessageId: $inlineId,
                    media: new InputMediaAudio($track->file_id),
                    replyMarkup: (new TrackInlineKeyboardFactory)->make([
                        'song_url' => $this->trackUrl,
                        'cover_url' => collect($metadata->thumbnails?->toArray() ?? [])->last()['url'] ?? $this->trackUrl,
                    ])->build(),
                );
                if ($result instanceof FailResult && ! str_contains($result->description ?? '', 'message is not modified')) {
                    Log::warning('SoundCloud inline media replacement rejected', ['description' => $result->description]);
                }
            } catch (ProtectedMediaException) {
                $safeStatus(__('telegram.soundcloud.protected'));
            } catch (\Throwable $e) {
                report($e);
                $safeStatus(__('telegram.soundcloud.inline.chosen.error'));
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
