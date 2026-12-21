<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Generic;

use App\Models\GenericMedia;
use App\Telegram\Keyboards\Inline\Generic\Buttons\DownloadGenericFormatButton;
use Phptg\BotApi\Type\InlineKeyboardButton;
use Phptg\BotApi\Type\InlineKeyboardMarkup;

class GenericMediaKeyboardFactory
{
    public function formatKeyboard(GenericMedia $media): InlineKeyboardMarkup
    {
        $rows = [];
        foreach ($media->formats as $format) {
            $rows[] = [(new DownloadGenericFormatButton($format))->toButton()];
        }
        if ($rows === []) {
            $rows[] = [(new DownloadGenericFormatButton(null))->toButton()];
        }
        $rows[] = [new InlineKeyboardButton(text: __('telegram.generic.source'), url: $media->displayUrl())];

        return new InlineKeyboardMarkup($rows);
    }

    public function sourceKeyboard(string $url): InlineKeyboardMarkup
    {
        return new InlineKeyboardMarkup([
            [new InlineKeyboardButton(text: __('telegram.generic.source'), url: $url)],
        ]);
    }
}
