<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Soundcloud\Playlist;

use App\Helpers\TelegramEmoji;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons\CancelSoundcloudPlaylistButton;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons\ConfirmSoundcloudPlaylistButton;
use Lowel\Telepath\Core\Router\Keyboard\InlineKeyboardBuilder;
use Phptg\BotApi\Type\InlineKeyboardMarkup;

class SoundcloudPlaylistKeyboardFactory
{
    public function confirmation(string $token, int $count, bool $customEmoji = true): InlineKeyboardMarkup
    {
        $confirm = (new ConfirmSoundcloudPlaylistButton($token, $count))
            ->setStyleSuccess();
        if ($customEmoji) {
            $confirm->setCustomEmojiId(TelegramEmoji::CHECK_ID);
        }

        $cancel = (new CancelSoundcloudPlaylistButton($token))
            ->setStyleDanger();

        return (new InlineKeyboardBuilder)
            ->row($confirm, $cancel)
            ->build();
    }
}
