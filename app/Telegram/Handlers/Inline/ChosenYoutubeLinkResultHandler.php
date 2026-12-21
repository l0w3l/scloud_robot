<?php

declare(strict_types=1);

namespace App\Telegram\Handlers\Inline;

use App\Jobs\Telegram\Youtube\UploadVideoAsInlineJob;
use App\Models\YoutubeVideoFormat;
use App\Telegram\Keyboards\Inline\Soundcloud\Track\TrackInlineKeyboardFactory;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InputMediaAudio;
use Phptg\BotApi\Type\InputMediaVideo;

class ChosenYoutubeLinkResultHandler
{
    const TAG = 'youtube_link_format_';

    public function pattern(): ?string
    {
        return self::TAG.'.+';
    }

    public function __invoke(): void
    {

        $chosenResult = Extrasense::update()->chosenInlineResult;

        $id = $chosenResult->resultId;

        $videoFormatId = str_replace(self::TAG, '', $id);

        $videoFormat = YoutubeVideoFormat::find($videoFormatId);

        if ($videoFormat === null || $chosenResult->inlineMessageId === null) {
            return;
        }

        if ($videoFormat->file_id) {
            $result = SpiritBox::editMessageMedia(
                media: $videoFormat->resolution === 'audio only'
                    ? new InputMediaAudio($videoFormat->file_id)
                    : new InputMediaVideo($videoFormat->file_id),
                inlineMessageId: $chosenResult->inlineMessageId,
                replyMarkup: (new TrackInlineKeyboardFactory)->make([
                    'song_url' => $videoFormat->video->url(),
                    'cover_url' => $videoFormat->video->thumbnail ?? $videoFormat->video->url(),
                ])->build(),
            );
            if (! $result instanceof FailResult || str_contains($result->description ?? '', 'message is not modified')) {
                return;
            }
            $videoFormat->update(['file_id' => null]);
        }

        UploadVideoAsInlineJob::dispatch(Extrasense::update(), $videoFormat)->onQueue('downloads');
    }
}
