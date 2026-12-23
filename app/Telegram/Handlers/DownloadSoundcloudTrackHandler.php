<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Jobs\Telegram\Generic\PrepareGenericMediaJob;
use App\Jobs\Telegram\Soundcloud\UploadSoundcloudPlaylistJob;
use App\Jobs\Telegram\Soundcloud\UploadTrackJob;
use App\Models\SoundcloudTrack;
use App\Services\Media\MediaUrlValidator;
use App\Services\Telegram\TelegramServiceInterface;
use Lowel\Telepath\Facades\Extrasense;
use Phptg\BotApi\FailResult;

class DownloadSoundcloudTrackHandler
{
    public function __invoke(TelegramServiceInterface $telegramService): void
    {
        $message = Extrasense::message();

        $playlistUrl = $telegramService->resolveSoundcloudPlaylistLink($message->text ?? '');
        if ($playlistUrl !== null) {
            UploadSoundcloudPlaylistJob::dispatch(Extrasense::update(), $playlistUrl, 'playlist')->onQueue('downloads');

            return;
        }

        $profileUrl = $telegramService->resolveSoundcloudProfileLink($message->text ?? '');
        if ($profileUrl !== null) {
            UploadSoundcloudPlaylistJob::dispatch(Extrasense::update(), $profileUrl, 'profile')->onQueue('downloads');

            return;
        }

        $existedTrack = $telegramService->resolveSoundcloudLink($message->text ?? '');

        if ($existedTrack instanceof SoundcloudTrack) {
            if ($existedTrack->file_id !== null) {
                $sent = $existedTrack->send();
                if (! $sent instanceof FailResult) {
                    return;
                }
                $existedTrack->update(['file_id' => null]);
            }
            UploadTrackJob::dispatch(Extrasense::update(), $existedTrack->page_url)->onQueue('downloads');
        } elseif (is_string($trackUrl = $existedTrack)) {
            UploadTrackJob::dispatch(Extrasense::update(), $trackUrl)->onQueue('downloads');
        } else {
            $genericUrl = app(MediaUrlValidator::class)->extractFromText($message->text ?? '', false);
            if ($genericUrl !== null) {
                PrepareGenericMediaJob::dispatch(Extrasense::update(), $genericUrl)->onQueue('downloads');
            }
        }
    }
}
