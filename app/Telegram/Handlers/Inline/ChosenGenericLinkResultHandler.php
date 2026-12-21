<?php

declare(strict_types=1);

namespace App\Telegram\Handlers\Inline;

use App\Jobs\Telegram\Generic\DownloadGenericInlineJob;
use App\Services\Media\MediaUrlValidator;
use App\Services\Telegram\GenericInlineService;
use Lowel\Telepath\Facades\Extrasense;

class ChosenGenericLinkResultHandler
{
    public function __invoke(MediaUrlValidator $validator): void
    {
        $chosen = Extrasense::update()->chosenInlineResult;
        if ($chosen?->inlineMessageId === null) {
            return;
        }

        $url = $validator->extractFromText($chosen->query, false);
        if ($url === null) {
            return;
        }

        foreach (['video', 'audio'] as $mode) {
            if (hash_equals(GenericInlineService::resultId($url, $mode), $chosen->resultId)) {
                DownloadGenericInlineJob::dispatch(Extrasense::update(), $url, $mode)->onQueue('downloads');

                return;
            }
        }
    }
}
