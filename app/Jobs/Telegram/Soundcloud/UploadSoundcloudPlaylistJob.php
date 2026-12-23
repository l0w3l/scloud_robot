<?php

namespace App\Jobs\Telegram\Soundcloud;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Helpers\TelegramEmoji;
use App\Services\Telegram\SoundcloudPlaylistPresenter;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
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
        public readonly string $playlistUrl,
        public readonly string $type = 'playlist',
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function () {
            $this->applyUserLocale();
            $isProfile = $this->type === 'profile';
            $metadataText = __($isProfile ? 'telegram.soundcloud.playlist.profile.metadata' : 'telegram.soundcloud.playlist.metadata');
            $errorText = __($isProfile ? 'telegram.soundcloud.playlist.profile.error' : 'telegram.soundcloud.playlist.error');
            $emptyText = __($isProfile ? 'telegram.soundcloud.playlist.profile.empty' : 'telegram.soundcloud.playlist.empty');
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
                    $metadataText,
                    $custom,
                ));
                if ($message instanceof FailResult) {
                    return;
                }

                $chatId = (int) $message->chat->id;
                $messageId = $message->messageId;

                try {
                    $soundcloud = app(SoundcloudService::class);
                    $playlist = $isProfile
                        ? $soundcloud->getProfileInfo($this->playlistUrl)
                        : $soundcloud->getPlaylistInfo($this->playlistUrl);
                } catch (\Throwable $e) {
                    report($e);
                    $presenter->edit(
                        $chatId,
                        $messageId,
                        fn (bool $custom) => $presenter->notice(
                            TelegramEmoji::ALERT_ID,
                            '❗️',
                            $errorText,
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
                        'soundcloud_id' => $track->soundcloud_id,
                        'uploader' => (string) ($track->uploader ?? ''),
                        'duration' => $track->duration,
                    ];
                }

                if ($normalized === []) {
                    $presenter->edit(
                        $chatId,
                        $messageId,
                        fn (bool $custom) => $presenter->notice(
                            TelegramEmoji::ALERT_ID,
                            '❗️',
                            $emptyText,
                            $custom,
                        ),
                    );

                    return;
                }

                $limit = $isProfile
                    ? max(1, (int) config('ytdlp.profile_max_tracks', 100))
                    : max(1, (int) config('ytdlp.playlist_max_tracks', 50));
                $available = count($normalized);
                if ($isProfile && $available > $limit && ($playlist->available ?? 0) > $available) {
                    $available = $playlist->available;
                }
                $selected = array_slice($normalized, 0, $limit);
                $total = count($selected);
                $payload = [
                    'playlist_url' => $this->playlistUrl,
                    'type' => $isProfile ? 'profile' : 'playlist',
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

                $presenter->edit(
                    $chatId,
                    $messageId,
                    fn (bool $custom) => $presenter->confirmation($payload, $token, $custom),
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
