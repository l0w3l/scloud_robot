<?php

namespace App\Jobs\Telegram\Soundcloud;

use App\Data\YtDlp\EventData;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\SoundcloudTrack;
use App\Services\Telegram\SoundcloudPlaylistPresenter;
use App\Services\Telegram\SoundcloudPlaylistRunStore;
use App\Services\Telegram\TelegramServiceInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\Extrasense;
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
        public readonly string $token = '',
        public readonly int $soundcloudId = 0,
        public readonly string $trackUploader = '',
        public readonly ?float $trackDuration = null,
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function () {
            $this->applyUserLocale();

            $presenter = app(SoundcloudPlaylistPresenter::class);
            $store = app(SoundcloudPlaylistRunStore::class);
            $runToken = $this->token !== '' ? $this->token : 'legacy:'.$this->chatId.':'.$this->statusMessageId;
            $store->ensure(
                $runToken,
                $this->playlistTitle,
                $this->total,
                $this->position,
                $this->trackTitle,
                $this->trackUrl,
                $this->soundcloudId,
                $this->trackUploader,
                $this->trackDuration,
            );

            /**
             * @param  array<string, mixed>|null  $run
             */
            $render = function (?array $run = null) use ($presenter, $store, $runToken): ?FailResult {
                $run ??= $store->get($runToken);
                if ($run === null) {
                    return null;
                }

                return $presenter->edit(
                    $this->chatId,
                    $this->statusMessageId,
                    fn (bool $custom) => $presenter->progress($run, $custom),
                );
            };

            $updateStatus = function (string $state, ?int $percent = null, bool $finished = false) use ($store, $runToken, $render): void {
                $run = $store->updateTrack($runToken, $this->position, $state, $percent, $finished);
                if ($run === null) {
                    return;
                }
                $render($run);
            };

            $completeWithAudio = function (SoundcloudTrack $track, bool $fromCache) use ($presenter, $store, $runToken, $render): bool {
                $run = $store->completeTrack($runToken, $this->position, 'done', [
                    'file_id' => $track->file_id,
                    'title' => $track->title,
                    'uploader' => $track->uploader,
                    'duration' => $track->duration,
                ]);
                if ($run === null) {
                    return true;
                }

                $result = $render($run);
                if ($result === null || $presenter->isNotModified($result)) {
                    return true;
                }

                Log::warning('SoundCloud playlist rich audio update failed, falling back', [
                    'track_id' => $track->id,
                    'description' => $result->description ?? null,
                ]);

                $runWithoutAudio = $store->completeTrack($runToken, $this->position, 'done', ['file_id' => null]);
                if ($runWithoutAudio !== null) {
                    $render($runWithoutAudio);
                }

                $sent = $track->send(reply: false);
                if ($sent instanceof FailResult) {
                    Log::warning('SoundCloud playlist track fallback send failed', [
                        'track_id' => $track->id,
                        'description' => $sent->description ?? null,
                    ]);
                    if ($fromCache) {
                        $track->update(['file_id' => null]);

                        return false;
                    }
                }

                return true;
            };

            $lock = Cache::lock('soundcloud:'.sha1($this->trackUrl), 1050);
            if (! $lock->get()) {
                $updateStatus('busy', finished: true);

                return;
            }

            try {
                $cachedTrack = $this->findCachedTrack();
                if ($cachedTrack !== null && $completeWithAudio($cachedTrack, true)) {
                    return;
                }

                $telegramService = app()->make(TelegramServiceInterface::class);
                $updateStatus('metadata');

                try {
                    $metadata = $telegramService->collectSoundcloudMetadata($this->trackUrl);
                } catch (ProtectedMediaException) {
                    $updateStatus('protected', finished: true);

                    return;
                } catch (TooLargeFileForDownloadException) {
                    $updateStatus('error_large', finished: true);

                    return;
                } catch (\Throwable $e) {
                    report($e);
                    $updateStatus('error', finished: true);

                    return;
                }

                if (($trackInfo = SoundcloudTrack::whereSoundcloudId($metadata->soundcloud_id)->first()) && $trackInfo->file_id !== null) {
                    if ($completeWithAudio($trackInfo, true)) {
                        return;
                    }
                    $trackInfo->update(['file_id' => null]);
                }

                $updateStatus('download', 0);
                $lastProgressAt = 0.0;
                $track = $telegramService->downloadSoundcloudTrack($this->trackUrl, $metadata, function (EventData $event) use (&$lastProgressAt, $updateStatus): void {
                    $now = microtime(true);
                    if ($event->type === 'download_progress') {
                        if ($now - $lastProgressAt < 2.0) {
                            return;
                        }
                        $lastProgressAt = $now;
                        $percent = $event->meta['percent'] ?? null;
                        $updateStatus('download', is_numeric($percent) ? (int) round((float) $percent) : null);
                    } elseif ($event->service === 'ExtractAudio') {
                        $updateStatus('extract', 100);
                    } elseif ($event->service === 'Metadata') {
                        $updateStatus('metadata_write', 100);
                    }
                });

                $completeWithAudio($track, false);
            } catch (ProtectedMediaException) {
                $updateStatus('protected', finished: true);
            } catch (\Throwable $e) {
                report($e);
                $updateStatus('error', finished: true);
            } finally {
                $lock->release();
            }
        });
    }

    private function findCachedTrack(): ?SoundcloudTrack
    {
        if ($this->soundcloudId > 0) {
            $track = SoundcloudTrack::query()
                ->where('soundcloud_id', $this->soundcloudId)
                ->whereNotNull('file_id')
                ->with('thumbnails')
                ->first();
            if ($track !== null) {
                return $track;
            }
        }

        return SoundcloudTrack::query()
            ->where('page_url', $this->trackUrl)
            ->whereNotNull('file_id')
            ->with('thumbnails')
            ->first();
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
