<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Jobs\Telegram\Generic\PrepareGenericMediaJob;
use App\Jobs\Telegram\Youtube\PullMetadataJob;
use App\Models\YoutubeVideo;
use App\Services\Media\MediaUrlValidator;
use App\Services\Telegram\TelegramServiceInterface;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\ChoseFormatInlineKeyboardFactory;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;

class DownloadYoutubeHandler
{
    public function __invoke(TelegramServiceInterface $telegramService): void
    {
        $message = Extrasense::message();

        $videoUrl = $telegramService->resolveYoutubeLink($message->text ?? '');

        if (($existedVideo = $videoUrl) instanceof YoutubeVideo) {
            SpiritBox::replyMessage(
                text: $videoUrl->title,
                replyMarkup: (new ChoseFormatInlineKeyboardFactory)->fromVideo($existedVideo)->build()
            );

            return;
        } elseif (is_string($videoUrl)) {
            PullMetadataJob::dispatch(Extrasense::update(), "https://youtu.be/{$videoUrl}")->onQueue('downloads');
        } else {
            $genericUrl = app(MediaUrlValidator::class)->extractFromText($message->text ?? '', false);
            if ($genericUrl !== null) {
                PrepareGenericMediaJob::dispatch(Extrasense::update(), $genericUrl)->onQueue('downloads');
            }
        }
    }
}
