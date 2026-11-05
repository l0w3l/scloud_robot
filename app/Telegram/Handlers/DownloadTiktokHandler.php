<?php

namespace App\Telegram\Handlers;

use App\Jobs\Telegram\Tiktok\UploadTiktokJob;
use App\Services\YtDlp\Tiktok\TiktokService;
use Lowel\Telepath\Facades\Extrasense;

class DownloadTiktokHandler
{
    public function __invoke(TiktokService $service): void
    {
        $url = $service->resolveLink(Extrasense::message()->text ?? '');
        if ($url !== null) {
            UploadTiktokJob::dispatch(Extrasense::update(), $url)->onQueue('downloads');
        }
    }
}
