<?php

declare(strict_types=1);

namespace App\Telegram\Handlers\Inline;

use App\Jobs\Telegram\Soundcloud\UploadTrackAsInlineJob;
use App\Models\SoundcloudSearchTrack;
use App\Models\SoundcloudTrack;
use App\Telegram\Keyboards\Inline\Soundcloud\Track\TrackInlineKeyboardFactory;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InputMediaAudio;

class ChosenSearchTrackResultHandler
{
    const TAG = 'soundcloud_search_tracks_';

    public function pattern(): ?string
    {
        return self::TAG.'.+';
    }

    public function __invoke(): void
    {
        $chosenResult = Extrasense::update()->chosenInlineResult;
        if ($chosenResult?->inlineMessageId === null) {
            return;
        }

        $id = $chosenResult->resultId;

        $trackId = str_replace(self::TAG, '', $id);

        $searchedTrack = SoundcloudSearchTrack::where('soundcloud_id', $trackId)->first();
        if ($searchedTrack === null) {
            return;
        }
        $trackUrl = $searchedTrack->webpage_url;

        if (($existedTrack = SoundcloudTrack::wherePageUrl($trackUrl)->first()) && $existedTrack->file_id !== null) {
            $result = SpiritBox::editMessageMedia(
                inlineMessageId: $chosenResult->inlineMessageId,
                media: new InputMediaAudio($existedTrack->file_id),
                replyMarkup: (new TrackInlineKeyboardFactory)->make([
                    'song_url' => $existedTrack->page_url,
                    'cover_url' => $existedTrack->thumbnails()->latest()->value('url') ?: $existedTrack->page_url,
                ])->build(),
            );
            if (! $result instanceof FailResult || str_contains($result->description ?? '', 'message is not modified')) {
                return;
            }
            $existedTrack->update(['file_id' => null]);
        }

        UploadTrackAsInlineJob::dispatch(Extrasense::update(), $trackUrl)->onQueue('downloads');
    }
}
