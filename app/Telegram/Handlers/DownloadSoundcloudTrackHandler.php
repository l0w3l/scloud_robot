<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Jobs\Telegram\Soundcloud\UploadTrackJob;
use App\Models\SoundcloudTrack;
use App\Services\Telegram\TelegramServiceInterface;
use Lowel\Telepath\Facades\Extrasense;

class DownloadSoundcloudTrackHandler
{
    public function __invoke(TelegramServiceInterface $telegramService): void
    {
        $message = Extrasense::message();

        $existedTrack = $telegramService->resolveSoundcloudLink($message->text ?? '');

        if ($existedTrack instanceof SoundcloudTrack) {
            $existedTrack->send();
        } elseif (is_string($trackUrl = $existedTrack)) {
            UploadTrackJob::dispatch(Extrasense::update(), $trackUrl)->onQueue('downloads');
        }
    }
}
