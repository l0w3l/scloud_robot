<?php

namespace App\Jobs\Telegram\Soundcloud;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\Update\Update;

class UploadSoundcloudPlaylistJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public readonly Update $context,
        public readonly string $playlistUrl
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function () {
            $this->applyUserLocale();
            $lock = Cache::lock('soundcloud:playlist:'.sha1($this->playlistUrl), 120);
            if (! $lock->get()) {
                try {
                    SpiritBox::replyMessage(__('telegram.common.busy'));
                } catch (\Throwable) {
                }

                return;
            }

            try {
                $message = SpiritBox::replyMessage(__('telegram.soundcloud.playlist.metadata'));
                if ($message instanceof FailResult) {
                    return;
                }
                $chatId = $message->chat->id;
                $messageId = $message->messageId;
                $updateStatus = function (string $text) use ($chatId, $messageId): void {
                    try {
                        SpiritBox::editMessageText(text: $text, chatId: $chatId, messageId: $messageId);
                    } catch (\Throwable $e) {
                        Log::debug('SoundCloud playlist status update failed', ['error' => $e->getMessage()]);
                    }
                };

                try {
                    $playlist = app(SoundcloudService::class)->getPlaylistInfo($this->playlistUrl);
                } catch (\Throwable $e) {
                    report($e);
                    $updateStatus(__('telegram.soundcloud.playlist.error'));

                    return;
                }

                $tracks = $playlist->tracks?->items() ?? [];
                if ($tracks === []) {
                    $updateStatus(__('telegram.soundcloud.playlist.empty'));

                    return;
                }

                $limit = max(1, (int) config('ytdlp.playlist_max_tracks', 50));
                $available = count($tracks);
                $selected = array_slice($tracks, 0, $limit);
                $total = count($selected);
                $title = Str::limit($playlist->title, 60);
                $updateStatus($available > $total
                    ? __('telegram.soundcloud.playlist.limited', ['title' => $title, 'available' => $available, 'count' => $total])
                    : __('telegram.soundcloud.playlist.started', ['title' => $title, 'count' => $total]));

                $position = 0;
                foreach ($selected as $track) {
                    if (! $track instanceof SoundcloudTrackInfoData) {
                        continue;
                    }
                    $trackUrl = $track->webpage_url !== '' ? $track->webpage_url : $track->page_url;
                    if ($trackUrl === '') {
                        continue;
                    }
                    $position++;
                    UploadSoundcloudPlaylistTrackJob::dispatch(
                        context: $this->context,
                        trackUrl: $trackUrl,
                        trackTitle: Str::limit($track->title ?: ($track->track ?: 'Track'), 80),
                        playlistTitle: $title,
                        position: $position,
                        total: $total,
                        chatId: $chatId,
                        statusMessageId: $messageId,
                    )->onQueue('downloads');
                }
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
