<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\GenericMedia;
use App\Telegram\Keyboards\Inline\Generic\GenericMediaKeyboardFactory;
use Phptg\BotApi\Type\Inline\InlineQueryResult;
use Phptg\BotApi\Type\Inline\InlineQueryResultArticle;
use Phptg\BotApi\Type\Inline\InlineQueryResultCachedAudio;
use Phptg\BotApi\Type\Inline\InlineQueryResultCachedPhoto;
use Phptg\BotApi\Type\Inline\InlineQueryResultCachedVideo;
use Phptg\BotApi\Type\Inline\InputTextMessageContent;

class GenericInlineService
{
    public static function resultId(string $url, string $mode): string
    {
        return 'generic_'.$mode.'_'.substr(hash('sha256', $url), 0, 40);
    }

    public static function cachedResultId(string $url, string $mode): string
    {
        return 'generic_cached_'.$mode.'_'.substr(hash('sha256', $url), 0, 40);
    }

    /**
     * @return InlineQueryResult[]
     */
    public function results(string $url, bool $useCache = true): array
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'media');
        $media = GenericMedia::query()->where('url_hash', hash('sha256', $url))->with('formats')->first();
        $keyboard = app(GenericMediaKeyboardFactory::class)->sourceKeyboard($url);
        $results = [];
        $formats = $media !== null ? $media->formats : collect();
        $onlyImages = $formats->isNotEmpty() && $formats->every(fn ($format) => $format->kind === 'image');

        $videoFormat = $useCache ? $formats->first(fn ($format) => $format->file_id && $format->kind === 'video') : null;
        $photoFormat = $useCache ? $formats->first(fn ($format) => $format->file_id && $format->kind === 'image') : null;
        if ($videoFormat !== null) {
            $results[] = new InlineQueryResultCachedVideo(
                id: self::cachedResultId($url, 'video'),
                videoFileId: $videoFormat->file_id,
                title: $media->title ?: __('telegram.generic.inline.video_title'),
                description: $url,
                replyMarkup: $keyboard,
            );
        } elseif ($photoFormat !== null) {
            $results[] = new InlineQueryResultCachedPhoto(
                id: self::cachedResultId($url, 'video'),
                photoFileId: $photoFormat->file_id,
                title: $media->title ?: __('telegram.generic.inline.video_title'),
                description: $url,
                replyMarkup: $keyboard,
            );
        } else {
            $results[] = new InlineQueryResultArticle(
                id: self::resultId($url, 'video'),
                title: __('telegram.generic.inline.video_title'),
                description: __('telegram.generic.inline.video_description', ['host' => $host]),
                thumbnailUrl: $media?->thumbnail,
                inputMessageContent: new InputTextMessageContent(__('telegram.generic.inline.loading')),
                replyMarkup: $keyboard,
            );
        }

        if (! $onlyImages) {
            $audioFormat = $useCache ? $formats->first(fn ($format) => $format->file_id && $format->kind === 'audio') : null;
            if ($audioFormat !== null) {
                $results[] = new InlineQueryResultCachedAudio(
                    id: self::cachedResultId($url, 'audio'),
                    audioFileId: $audioFormat->file_id,
                    caption: $media->title,
                    replyMarkup: $keyboard,
                );
            } else {
                $results[] = new InlineQueryResultArticle(
                    id: self::resultId($url, 'audio'),
                    title: __('telegram.generic.inline.audio_title'),
                    description: __('telegram.generic.inline.audio_description'),
                    thumbnailUrl: $media?->thumbnail,
                    inputMessageContent: new InputTextMessageContent(__('telegram.generic.inline.loading')),
                    replyMarkup: $keyboard,
                );
            }
        }

        return $results;
    }
}
