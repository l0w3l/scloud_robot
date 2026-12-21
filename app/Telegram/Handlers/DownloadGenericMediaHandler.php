<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Jobs\Telegram\Generic\PrepareGenericMediaJob;
use App\Services\Media\MediaUrlValidator;
use Lowel\Telepath\Facades\Extrasense;

class DownloadGenericMediaHandler
{
    public function __invoke(MediaUrlValidator $validator): void
    {
        $message = Extrasense::message();
        $url = $validator->extractFromText($message->text ?? '', false);
        if ($url === null) {
            return;
        }

        PrepareGenericMediaJob::dispatch(Extrasense::update(), $url)->onQueue('downloads');
    }
}
