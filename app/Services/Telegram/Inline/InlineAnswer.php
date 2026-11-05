<?php

namespace App\Services\Telegram\Inline;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Phptg\BotApi\Curl\CurlException;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Type\Inline\InlineQueryResultsButton;

class InlineAnswer
{
    public function __construct(private InlineRequestContext $context) {}

    public function send(string $inlineQueryId, array $results, int $cacheTime = 1, bool $isPersonal = true, ?string $nextOffset = null, ?InlineQueryResultsButton $button = null): bool|FailResult
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if (! $this->context->current()) {
                return false;
            }
            try {
                $result = app(TelegramBotApi::class)->withLogger(null)->answerInlineQuery($inlineQueryId, $results, $cacheTime, $isPersonal, $nextOffset, $button);
                if ($result instanceof FailResult) {
                    // Expired IDs are terminal; repeating them only increases queue/network load.
                    Log::notice('Inline answer rejected', ['query_id' => $inlineQueryId, 'error_code' => $result->errorCode]);
                }

                return $result;
            } catch (ConnectionException|CurlException $e) {
                if ($attempt === 1 || $this->context->remaining() < 2) {
                    Log::warning('Inline answer connection failed', ['query_id' => $inlineQueryId]);

                    return false;
                }
            }
        }

        return false;
    }
}
