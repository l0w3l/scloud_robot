<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Data\YtDlp\Generic\DownloadedMediaData;
use App\Models\GenericMedia;
use App\Models\GenericMediaFormat;
use App\Services\YtDlp\Generic\GenericMediaService;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InlineKeyboardMarkup;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\InputMedia;
use Phptg\BotApi\Type\InputMediaAudio;
use Phptg\BotApi\Type\InputMediaPhoto;
use Phptg\BotApi\Type\InputMediaVideo;
use Phptg\BotApi\Type\Message;
use Phptg\BotApi\Type\PhotoSize;

class GenericMediaDelivery
{
    public function caption(GenericMedia $media): string
    {
        return app(GenericMediaService::class)->caption($media, Extrasense::profile()->username ?: null);
    }

    public function sendToChat(
        GenericMedia $media,
        GenericMediaFormat $format,
        DownloadedMediaData $file,
        int|string|null $chatId,
        InlineKeyboardMarkup $keyboard,
    ): Message|FailResult {
        $input = new InputFile($file->path);
        $caption = $this->caption($media);

        return match ($file->kind) {
            'audio' => SpiritBox::sendAudio(
                audio: $input,
                chatId: $chatId,
                caption: $caption,
                duration: $media->duration,
                performer: $media->uploader,
                title: $media->title,
                replyMarkup: $keyboard,
            ),
            'image' => SpiritBox::sendPhoto(
                photo: $input,
                chatId: $chatId,
                caption: $caption,
                replyMarkup: $keyboard,
            ),
            default => SpiritBox::sendVideo(
                video: $input,
                chatId: $chatId,
                caption: $caption,
                duration: $media->duration,
                width: $format->width,
                height: $format->height,
                supportsStreaming: true,
                replyMarkup: $keyboard,
            ),
        };
    }

    public function sendCached(
        GenericMedia $media,
        GenericMediaFormat $format,
        int|string|null $chatId,
        InlineKeyboardMarkup $keyboard,
    ): Message|FailResult {
        if ($format->file_id === null) {
            throw new \RuntimeException('Format has no Telegram file_id.');
        }

        $caption = $this->caption($media);

        return match ($format->kind) {
            'audio' => SpiritBox::sendAudio(
                audio: $format->file_id,
                chatId: $chatId,
                caption: $caption,
                duration: $media->duration,
                performer: $media->uploader,
                title: $media->title,
                replyMarkup: $keyboard,
            ),
            'image' => SpiritBox::sendPhoto(
                photo: $format->file_id,
                chatId: $chatId,
                caption: $caption,
                replyMarkup: $keyboard,
            ),
            default => SpiritBox::sendVideo(
                video: $format->file_id,
                chatId: $chatId,
                caption: $caption,
                duration: $media->duration,
                width: $format->width,
                height: $format->height,
                supportsStreaming: true,
                replyMarkup: $keyboard,
            ),
        };
    }

    public function inputMedia(string $kind, string $fileId): InputMedia
    {
        return match ($kind) {
            'audio' => new InputMediaAudio($fileId),
            'image' => new InputMediaPhoto($fileId),
            default => new InputMediaVideo($fileId, supportsStreaming: true),
        };
    }

    public function fileId(Message $message, string $kind): ?string
    {
        return match ($kind) {
            'audio' => $message->audio !== null ? $message->audio->fileId : null,
            'image' => ($lastPhoto = collect($message->photo ?? [])->last()) instanceof PhotoSize ? $lastPhoto->fileId : null,
            default => $message->video !== null
                ? $message->video->fileId
                : ($message->document !== null ? $message->document->fileId : null),
        };
    }
}
