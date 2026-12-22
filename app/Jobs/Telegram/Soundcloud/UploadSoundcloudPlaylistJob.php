<?php

namespace App\Jobs\Telegram\Soundcloud;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Helpers\TelegramEmoji;
use App\Services\Telegram\SoundcloudPlaylistPresenter;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\SoundcloudPlaylistKeyboardFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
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
                $presenter = app(SoundcloudPlaylistPresenter::class);
                $message = $presenter->reply(fn (bool $custom) => $presenter->notice(
                    TelegramEmoji::SEARCH_ID,
                    '🔎',
                    __('telegram.soundcloud.playlist.metadata'),
                    $custom,
                ));
                if ($message instanceof FailResult) {
                    return;
                }

                $chatId = (int) $message->chat->id;
                $messageId = $message->messageId;

                try {
                    $playlist = app(SoundcloudService::class)->getPlaylistInfo($this->playlistUrl);
                } catch (\Throwable $e) {
                    report($e);
                    $presenter->edit(
                        $chatId,
                        $messageId,
                        fn (bool $custom) => $presenter->notice(
                            TelegramEmoji::ALERT_ID,
                            '❗️',
                            __('telegram.soundcloud.playlist.error'),
                            $custom,
                        ),
                    );

                    return;
                }

                $normalized = [];
                foreach ($playlist->tracks?->items() ?? [] as $track) {
                    if (! $track instanceof SoundcloudTrackInfoData) {
                        continue;
                    }
                    $trackUrl = $track->webpage_url !== '' ? $track->webpage_url : $track->page_url;
                    if ($trackUrl === '') {
                        continue;
                    }
                    $normalized[] = [
                        'url' => $trackUrl,
                        'title' => Str::limit($track->title ?: ($track->track ?: 'Track'), 80),
                    ];
                }

                if ($normalized === []) {
                    $presenter->edit(
                        $chatId,
                        $messageId,
                        fn (bool $custom) => $presenter->notice(
                            TelegramEmoji::ALERT_ID,
                            '❗️',
                            __('telegram.soundcloud.playlist.empty'),
                            $custom,
                        ),
                    );

                    return;
                }

                $limit = max(1, (int) config('ytdlp.playlist_max_tracks', 50));
                $available = count($normalized);
                $selected = array_slice($normalized, 0, $limit);
                $total = count($selected);
                $payload = [
                    'playlist_url' => $this->playlistUrl,
                    'title' => Str::limit($playlist->title, 60),
                    'uploader' => Str::limit($playlist->uploader, 60),
                    'available' => $available,
                    'total' => $total,
                    'tracks' => $selected,
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'user_id' => (int) Extrasense::user()->id,
                ];

                $token = bin2hex(random_bytes(12));
                Cache::put('soundcloud:playlist:pending:'.$token, $payload, now()->addMinutes(30));

                $keyboardFactory = app(SoundcloudPlaylistKeyboardFactory::class);
                $presenter->edit(
                    $chatId,
                    $messageId,
                    fn (bool $custom) => $presenter->confirmation($payload, $custom),
                    fn (bool $custom) => $keyboardFactory->confirmation($token, $total, $custom),
                );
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
