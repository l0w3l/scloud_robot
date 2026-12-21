<?php

namespace App\Jobs\Telegram\Youtube;

use App\Exceptions\Services\Soundcloud\BadFormatsException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Models\YoutubeVideo;
use App\Services\Telegram\TelegramServiceInterface;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\ChoseFormatInlineKeyboardFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\Update\Update;

class PullMetadataJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(
        public Update $context,
        public string $videoUrl,
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function () {
            $this->applyUserLocale();
            $telegramService = app()->make(TelegramServiceInterface::class);
            $message = SpiritBox::replyMessage(__('telegram.youtube.inline.chosen.metadata'));
            if ($message instanceof FailResult) {
                return;
            }

            try {
                $youtubeVideoData = $telegramService->collectYoutubeMetadata($this->videoUrl);
                if ($youtubeVideoData === null) {
                    throw new \RuntimeException('YouTube metadata was not returned.');
                }

                YoutubeVideo::createFor($youtubeVideoData);

                SpiritBox::editMessageText(
                    messageId: $message->messageId,
                    chatId: $message->chat->id,
                    text: '<b>'.e($youtubeVideoData->title).'</b>',
                    replyMarkup: (new ChoseFormatInlineKeyboardFactory)->fromVideo($youtubeVideoData)->build()
                );
            } catch (TooLargeFileForDownloadException) {
                SpiritBox::editMessageText(
                    messageId: $message->messageId,
                    chatId: $message->chat->id,
                    text: __('telegram.youtube.handlers.link.error_large'),
                );
            } catch (BadFormatsException $e) {
                $error = strtolower($e->getMessage());
                $text = __('telegram.youtube.handlers.link.error');
                if (str_contains($error, 'this video is unavailable')
                    || str_contains($error, 'video is unavailable')
                    || str_contains($error, 'private video')
                    || str_contains($error, 'has been removed')
                    || str_contains($error, 'not available')) {
                    $text = __('telegram.youtube.handlers.link.unavailable');
                    Log::notice('YouTube video unavailable', ['url' => $this->videoUrl, 'error' => $e->getMessage()]);
                } elseif (str_contains($error, 'sign in')
                    || str_contains($error, 'not a bot')
                    || str_contains($error, 'confirm you')
                    || str_contains($error, 'login required')) {
                    $text = __('telegram.youtube.handlers.link.restricted');
                    Log::warning('YouTube requires authentication', ['url' => $this->videoUrl, 'error' => $e->getMessage()]);
                } else {
                    report($e);
                }
                SpiritBox::editMessageText(
                    messageId: $message->messageId,
                    chatId: $message->chat->id,
                    text: $text,
                );
            } catch (\Throwable $e) {
                report($e);
                SpiritBox::editMessageText(
                    messageId: $message->messageId,
                    chatId: $message->chat->id,
                    text: __('telegram.youtube.handlers.link.error'),
                );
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
