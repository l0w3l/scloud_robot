<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Cache;
use Phptg\BotApi\Type\Inline\InlineQueryResult;
use Phptg\BotApi\Type\Inline\InlineQueryResultArticle;
use Phptg\BotApi\Type\Inline\InlineQueryResultCachedVideo;
use Phptg\BotApi\Type\Inline\InputTextMessageContent;
use Phptg\BotApi\Type\InlineKeyboardButton;
use Phptg\BotApi\Type\InlineKeyboardMarkup;

class TiktokInlineService
{
    public static function resultId(string $url): string
    {
        return 'tiktok_download_'.substr(hash('sha256', $url), 0, 48);
    }

    public static function cacheKey(string $url): string
    {
        return 'tiktok:inline-video:'.hash('sha256', $url);
    }

    public static function keyboard(string $url): InlineKeyboardMarkup
    {
        return new InlineKeyboardMarkup([[new InlineKeyboardButton(text: 'TikTok', url: $url)]]);
    }

    public function result(string $url): InlineQueryResult
    {
        $fileId = Cache::get(self::cacheKey($url));
        if (is_string($fileId) && $fileId !== '') {
            return new InlineQueryResultCachedVideo(
                id: 'tiktok_cached_'.substr(hash('sha256', $url), 0, 48),
                videoFileId: $fileId,
                title: __('telegram.tiktok.inline.title'),
                replyMarkup: self::keyboard($url),
            );
        }

        return new InlineQueryResultArticle(
            id: self::resultId($url),
            title: __('telegram.tiktok.inline.title'),
            inputMessageContent: new InputTextMessageContent(__('telegram.tiktok.inline.loading')),
            replyMarkup: self::keyboard($url),
            description: __('telegram.tiktok.inline.description'),
        );
    }
}
