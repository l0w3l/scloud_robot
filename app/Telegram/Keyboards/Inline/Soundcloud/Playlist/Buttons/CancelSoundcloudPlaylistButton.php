<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons;

use App\Services\Telegram\SoundcloudPlaylistPresenter;
use Illuminate\Support\Facades\Cache;
use Lowel\Telepath\Core\Router\Keyboard\Buttons\Inline\AbstractCallbackButton;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;

class CancelSoundcloudPlaylistButton extends AbstractCallbackButton
{
    public function __construct(
        public string $token = '',
    ) {}

    public function handle(): void
    {
        $token = $this->resolveCallbackData();
        $cacheKey = 'soundcloud:playlist:pending:'.$token;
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
        if ($chatId !== 0 && $messageId !== 0) {
            $presenter = app(SoundcloudPlaylistPresenter::class);
            $cancelledText = __(
                ($payload['type'] ?? 'playlist') === 'profile'
                    ? 'telegram.soundcloud.playlist.profile.cancelled'
                    : 'telegram.soundcloud.playlist.confirm.cancelled',
            );
            $presenter->edit(
                $chatId,
                $messageId,
                fn (bool $custom) => $presenter->notice(
                    null,
                    '✖️',
                    $cancelledText,
                    $custom,
                    true,
                ),
            );
        }

        SpiritBox::answerCallbackQuery(text: __('telegram.soundcloud.playlist.confirm.cancelled_toast'));
    }

    public function getCallbackData(): string
    {
        return $this->token;
    }

    public function getText(): string
    {
        return __('telegram.soundcloud.playlist.confirm.cancel_button');
    }
}
