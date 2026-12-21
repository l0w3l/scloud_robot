<?php

namespace App\Telegram\Handlers;

use App\Jobs\Telegram\Generic\PrepareGenericMediaJob;
use App\Jobs\Telegram\Tiktok\UploadTiktokJob;
use App\Services\Media\MediaUrlValidator;
use App\Services\YtDlp\Tiktok\TiktokService;
use Lowel\Telepath\Facades\Extrasense;

class DownloadTiktokHandler
{
    public function __invoke(TiktokService $service): void
    {
        $text = Extrasense::message()->text ?? '';
        $url = $service->resolveLink($text);
        if ($url !== null) {
            UploadTiktokJob::dispatch(Extrasense::update(), $url)->onQueue('downloads');
        } else {
            $genericUrl = app(MediaUrlValidator::class)->extractFromText($text, false);
            if ($genericUrl !== null) {
                PrepareGenericMediaJob::dispatch(Extrasense::update(), $genericUrl)->onQueue('downloads');
            }
        }
    }
}
