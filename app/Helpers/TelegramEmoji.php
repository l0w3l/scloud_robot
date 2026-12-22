<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Telegram custom emoji IDs taken from the official "Topics" sticker set
 * (returned by getForumTopicIconStickers) so they stay valid for every bot.
 */
final class TelegramEmoji
{
    public const MUSIC_ID = '5310045076531978942'; // 🎵

    public const NOTES_ID = '5377317729109811382'; // 🎶

    public const FIRE_ID = '5312241539987020022'; // 🔥

    public const SEARCH_ID = '5309965701241379366'; // 🔎

    public const CHECK_ID = '5237699328843200968'; // ✅

    public const BOLT_ID = '5312016608254762256'; // ⚡️

    public const ALERT_ID = '5379748062124056162'; // ❗️

    public const MEMO_ID = '5373251851074415873'; // 📝

    public const STAR_ID = '5235579393115438657'; // ⭐️

    public static function tag(?string $customEmojiId, string $emoji, bool $custom = true): string
    {
        if (! $custom || $customEmojiId === null || $customEmojiId === '') {
            return $emoji;
        }

        return '<tg-emoji emoji-id="'.$customEmojiId.'">'.$emoji.'</tg-emoji>';
    }
}
