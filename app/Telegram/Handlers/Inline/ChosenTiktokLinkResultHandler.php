<?php

namespace App\Telegram\Handlers\Inline;

use App\Jobs\Telegram\Tiktok\UploadTiktokJob;
use App\Services\Telegram\TiktokInlineService;
use App\Services\YtDlp\Tiktok\TiktokService;
use Lowel\Telepath\Facades\Extrasense;

class ChosenTiktokLinkResultHandler
{
    public function __invoke(TiktokService $service): void
    {
        $chosen = Extrasense::update()->chosenInlineResult;
        if ($chosen?->inlineMessageId === null) {
            return;
        }
        $url = $service->resolveLink($chosen->query);
        if ($url === null || ! hash_equals(TiktokInlineService::resultId($url), $chosen->resultId)) {
            return;
        }

        UploadTiktokJob::dispatch(Extrasense::update(), $url)->onQueue('downloads');
    }
}
