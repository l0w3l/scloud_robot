<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons;

use App\Jobs\Telegram\Soundcloud\UploadSoundcloudPlaylistTrackJob;
use App\Services\Telegram\SoundcloudPlaylistPresenter;
use App\Services\Telegram\SoundcloudPlaylistRunStore;
use Illuminate\Support\Facades\Cache;
use Lowel\Telepath\Core\Router\Keyboard\Buttons\Inline\AbstractCallbackButton;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;

class ConfirmSoundcloudPlaylistButton extends AbstractCallbackButton
{
    public function __construct(
        public string $token = '',
        public int $count = 0,
    ) {}

    public function handle(): void
    {
        $token = $this->resolveCallbackData();
        $cacheKey = 'soundcloud:playlist:pending:'.$token;
        $lock = Cache::lock('soundcloud:playlist:confirm:'.$token, 30);

        if (! $lock->get()) {
            SpiritBox::answerCallbackQuery(text: __('telegram.soundcloud.playlist.confirm.already'));

            return;
        }

        try {
            $payload = Cache::get($cacheKey);
            if (! is_array($payload)) {
                SpiritBox::answerCallbackQuery(
                    text: __('telegram.soundcloud.playlist.confirm.expired'),
                    showAlert: true,
                );

                return;
            }

            if ((int) ($payload['user_id'] ?? 0) !== (int) Extrasense::user()->id) {
                SpiritBox::answerCallbackQuery(
                    text: __('telegram.soundcloud.playlist.confirm.foreign'),
                    showAlert: true,
                );

                return;
            }

            Cache::forget($cacheKey);

            $chatId = (int) ($payload['chat_id'] ?? 0);
            $messageId = (int) ($payload['message_id'] ?? 0);
            $title = (string) ($payload['title'] ?? '');
            $tracks = is_array($payload['tracks'] ?? null) ? array_values($payload['tracks']) : [];

            $store = app(SoundcloudPlaylistRunStore::class);
            $run = $store->create($token, $title, $tracks, (string) ($payload['type'] ?? 'playlist'));
            $total = (int) $run['total'];

            $presenter = app(SoundcloudPlaylistPresenter::class);
            $update = Extrasense::update();

            if ($chatId !== 0 && $messageId !== 0) {
                $presenter->edit(
                    $chatId,
                    $messageId,
                    fn (bool $custom) => $presenter->progress($run, $custom),
                );
            }

            $position = 0;
            foreach ($run['tracks'] as $track) {
                $trackUrl = (string) ($track['url'] ?? '');
                if ($trackUrl === '') {
                    continue;
                }
                $position++;
                UploadSoundcloudPlaylistTrackJob::dispatch(
                    context: $update,
                    trackUrl: $trackUrl,
                    trackTitle: (string) ($track['title'] ?? 'Track'),
                    playlistTitle: $title,
                    position: $position,
                    total: $total,
                    chatId: $chatId,
                    statusMessageId: $messageId,
                    token: $token,
                    soundcloudId: (int) ($track['soundcloud_id'] ?? 0),
                    trackUploader: (string) ($track['uploader'] ?? ''),
                    trackDuration: is_numeric($track['duration'] ?? null) ? (float) $track['duration'] : null,
                )->onQueue('downloads');
            }

            SpiritBox::answerCallbackQuery(text: __('telegram.soundcloud.playlist.confirm.started_toast'));
        } finally {
            $lock->release();
        }
    }

    public function getCallbackData(): string
    {
        return $this->token;
    }

    public function getText(): string
    {
        return $this->count > 0
            ? __('telegram.soundcloud.playlist.confirm.confirm_button', ['count' => $this->count])
            : __('telegram.soundcloud.playlist.confirm.confirm_button_generic');
    }
}
