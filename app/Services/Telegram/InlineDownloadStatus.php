<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InlineKeyboardMarkup;

class InlineDownloadStatus
{
    public function update(string $inlineMessageId, string $text, ?InlineKeyboardMarkup $replyMarkup = null): void
    {
        $key = 'inline-download-status:'.hash('sha256', $inlineMessageId);
        $fingerprint = hash('sha256', serialize([$text, $replyMarkup]));
        try {
            Cache::lock($key.':lock', 30)->block(5, function () use ($key, $fingerprint, $inlineMessageId, $text, $replyMarkup) {
                if (Cache::get($key) === $fingerprint) {
                    return;
                }
                // Uncached audio results send InputTextMessageContent until the full track is ready.
                $result = SpiritBox::editMessageText(text: $text, inlineMessageId: $inlineMessageId, replyMarkup: $replyMarkup);
                if (! $result instanceof FailResult || str_contains($result->description ?? '', 'message is not modified')) {
                    Cache::put($key, $fingerprint, 3600);
                }
            });
        } catch (\Throwable $e) {
            Log::debug('Inline download status update failed', ['error' => $e->getMessage()]);
        }
    }
}
