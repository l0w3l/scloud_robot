<?php

declare(strict_types=1);

namespace App\Telegram\Handlers\Inline;

use App\Data\YtDlp\Soundcloud\SoundcloudTrackInfoData;
use App\Exceptions\Services\Soundcloud\BadFormatsException;
use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Exceptions\TooLargeFileForDownloadException;
use App\Jobs\Telegram\Soundcloud\RefreshSoundcloudTrackThumbnailJob;
use App\Models\GenericMedia;
use App\Models\SoundcloudSearchTrack;
use App\Models\SoundcloudTrack;
use App\Models\YoutubeVideo;
use App\Models\YoutubeVideoFormat;
use App\Services\Media\MediaUrlValidator;
use App\Services\Media\SoundcloudCoverService;
use App\Services\Telegram\GenericInlineService;
use App\Services\Telegram\Inline\InlineAnswer;
use App\Services\Telegram\TelegramServiceInterface;
use App\Services\Telegram\TiktokInlineService;
use App\Services\YtDlp\Tiktok\TiktokService;
use App\Telegram\Keyboards\Inline\Soundcloud\Track\TrackInlineKeyboardFactory;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\Extrasense;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\Inline\InlineQueryResult;
use Phptg\BotApi\Type\Inline\InlineQueryResultArticle;
use Phptg\BotApi\Type\Inline\InlineQueryResultAudio;
use Phptg\BotApi\Type\Inline\InlineQueryResultCachedAudio;
use Phptg\BotApi\Type\Inline\InlineQueryResultCachedVideo;
use Phptg\BotApi\Type\Inline\InlineQueryResultsButton;
use Phptg\BotApi\Type\Inline\InputTextMessageContent;

class SearchTracksHandler
{
    const LIMIT = 20;

    public function __invoke(TelegramServiceInterface $telegramService): void
    {
        $inlineQuery = Extrasense::update()->inlineQuery;
        $rawText = trim(preg_replace('/\s+/u', ' ', mb_strtolower($inlineQuery->query)) ?? '');
        if ($rawText !== '' && mb_strlen($rawText) < 3) {
            app(InlineAnswer::class)->send($inlineQuery->id, [], cacheTime: 1);

            return;
        }

        $tiktokUrl = app(TiktokService::class)->resolveLink($inlineQuery->query);
        if ($tiktokUrl !== null) {
            app(InlineAnswer::class)->send(
                inlineQueryId: $inlineQuery->id,
                results: [app(TiktokInlineService::class)->result($tiktokUrl)],
                cacheTime: 5,
                isPersonal: true,
            );

            return;
        }

        $offset = min(max(0, (int) $inlineQuery->offset), 1000);
        $existedTrack = $telegramService->resolveSoundcloudLink($inlineQuery->query);

        if ($existedTrack !== null) {
            self::handleSoundcloudSearchQuery($telegramService, $existedTrack);

            return;
        }

        $youtubeVideo = $telegramService->resolveYoutubeLink($inlineQuery->query);

        if ($youtubeVideo !== null) {
            self::handleYoutubeSearchQuery($telegramService, $youtubeVideo);

            return;
        }

        $urlValidator = app(MediaUrlValidator::class);
        if ($urlValidator->containsUrl($inlineQuery->query)) {
            $genericUrl = $urlValidator->extractFromText($inlineQuery->query, false);
            if ($genericUrl === null) {
                app(InlineAnswer::class)->send($inlineQuery->id, [], cacheTime: 1);

                return;
            }

            $genericInline = app(GenericInlineService::class);
            $answer = app(InlineAnswer::class)->send(
                inlineQueryId: $inlineQuery->id,
                results: $genericInline->results($genericUrl),
                cacheTime: 5,
                isPersonal: true,
                button: new InlineQueryResultsButton('@'.Extrasense::profile()->username, startParameter: 'add'),
            );
            if ($answer instanceof FailResult
                && (str_contains(strtolower($answer->description ?? ''), 'file')
                    || str_contains(strtolower($answer->description ?? ''), 'identifier'))) {
                GenericMedia::query()->where('url_hash', hash('sha256', $genericUrl))->first()?->formats()->update(['file_id' => null]);
                app(InlineAnswer::class)->send(
                    inlineQueryId: $inlineQuery->id,
                    results: $genericInline->results($genericUrl, false),
                    cacheTime: 5,
                    isPersonal: true,
                    button: new InlineQueryResultsButton('@'.Extrasense::profile()->username, startParameter: 'add'),
                );
            }

            return;
        }

        if (empty($rawText)) {
            $user = Auth::guard('telegram')->user();

            $tracksByUser = $user->soundcloudTracks()
                ->offset($offset)
                ->limit(self::LIMIT)
                ->latest('user_soundcloud_tracks.updated_at')
                ->get();

            self::answerInlineQuerySoundcloud($tracksByUser->all());
        } else {
            try {
                $tracksFromSearch = $telegramService->smartSoundcloudSearch(mb_substr($rawText, 0, 200), $offset, self::LIMIT);
            } catch (ProcessTimedOutException|BadFormatsException $e) {
                Log::notice('Inline search unavailable', ['reason' => class_basename($e)]);
                $tracksFromSearch = [];
            } catch (\Throwable $e) {
                Log::warning('Inline search failed', ['reason' => class_basename($e)]);
                $tracksFromSearch = [];
            }

            self::answerInlineQuerySoundcloud($tracksFromSearch);
        }
    }

    private static function handleSoundcloudSearchQuery(TelegramServiceInterface $telegramService, SoundcloudTrack|string $existedTrack): void
    {
        if ($existedTrack instanceof SoundcloudTrack) {
            self::answerInlineQuerySoundcloud($existedTrack);
        } elseif (is_string($trackUrl = $existedTrack)) {
            try {
                $metadata = $telegramService->collectSoundcloudMetadata($trackUrl);
            } catch (TooLargeFileForDownloadException|ProtectedMediaException) {
                app(InlineAnswer::class)->send(
                    inlineQueryId: Extrasense::update()->inlineQuery->id,
                    results: [],
                    cacheTime: 1,
                );

                return;
            }

            if ($existedTrack = SoundcloudTrack::whereSoundcloudId($metadata->soundcloud_id)->first()) {
                self::answerInlineQuerySoundcloud($existedTrack);

                return;
            }

            SoundcloudSearchTrack::updateOrCreate(
                ['soundcloud_id' => $metadata->soundcloud_id],
                ['webpage_url' => $trackUrl],
            );
            $metadata->webpage_url = $trackUrl;
            self::answerInlineQuerySoundcloud($metadata);
        }
    }

    public static function answerInlineQuerySoundcloud(array|SoundcloudTrack|SoundcloudTrackInfoData $trackInfo): bool|FailResult
    {
        if ($trackInfo instanceof SoundcloudTrack || $trackInfo instanceof SoundcloudTrackInfoData) {
            return app(InlineAnswer::class)->send(
                inlineQueryId: Extrasense::update()->inlineQuery->id,
                results: [
                    self::resolveInlineQueryResultSoundcloud($trackInfo),
                ],
                cacheTime: 300,
                isPersonal: true,
                button: new InlineQueryResultsButton('@'.Extrasense::profile()->username, startParameter: 'add'),
            );
        } else {
            $trackInfoCollection = $trackInfo;

            return app(InlineAnswer::class)->send(
                inlineQueryId: Extrasense::update()->inlineQuery->id,
                results: [
                    ...array_map(fn (SoundcloudTrack|SoundcloudTrackInfoData $trackInfo) => self::resolveInlineQueryResultSoundcloud($trackInfo), $trackInfoCollection),
                ],
                cacheTime: 5,
                isPersonal: true,
                nextOffset: count($trackInfoCollection) >= self::LIMIT ? (string) (min(1000, (int) Extrasense::update()->inlineQuery->offset) + self::LIMIT) : '',
                button: new InlineQueryResultsButton('@'.Extrasense::profile()->username, startParameter: 'add'),
            );
        }
    }

    public static function resolveInlineQueryResultSoundcloud(SoundcloudTrack|SoundcloudTrackInfoData $trackInfo): InlineQueryResult
    {
        if ($trackInfo instanceof SoundcloudTrack) {
            self::refreshThumbnailIfNeeded($trackInfo);
            $coverUrl = $trackInfo->coverUrl();

            return new InlineQueryResultCachedAudio(
                id: 'soundcloud_tracks_'.$trackInfo->soundcloud_id,
                audioFileId: $trackInfo->file_id,
                caption: '@'.Extrasense::profile()->username,
                replyMarkup: (new TrackInlineKeyboardFactory)->make([
                    'song_url' => $trackInfo->page_url,
                    'cover_url' => $coverUrl ?: $trackInfo->page_url,
                ])->build(),
            );
        } else {
            $coverUrl = app(SoundcloudCoverService::class)->bestUrl($trackInfo->thumbnails?->toArray() ?? [])
                ?: $trackInfo->webpage_url;

            return new InlineQueryResultAudio(
                id: 'soundcloud_search_tracks_'.$trackInfo->soundcloud_id,
                audioUrl: route('soundcloud.stream', ['hash' => base64_encode($trackInfo->webpage_url)]).'.mp3?v=30',
                title: (string) ($trackInfo->track ?? $trackInfo->title ?? 'Track'),
                performer: (string) ($trackInfo->uploader ?? ''),
                audioDuration: 30,
                replyMarkup: (new TrackInlineKeyboardFactory)->make([
                    'song_url' => $trackInfo->webpage_url,
                    'cover_url' => $coverUrl,
                ])->build(), // Telegram поймет, что это короткий фрагмент

                inputMessageContent: new InputTextMessageContent(
                    __('telegram.soundcloud.inline.chosen.initial')
                )
            );
        }
    }

    private static function refreshThumbnailIfNeeded(SoundcloudTrack $track): void
    {
        if ($track->thumbnail_synced_at !== null || ! is_string($track->file_id) || $track->file_id === '') {
            return;
        }

        if (! Cache::add('soundcloud:thumb-refresh:'.$track->id, true, 3600)) {
            return;
        }

        try {
            RefreshSoundcloudTrackThumbnailJob::dispatch($track->id)->onQueue('downloads');
        } catch (\Throwable $e) {
            Cache::forget('soundcloud:thumb-refresh:'.$track->id);
            Log::debug('SoundCloud thumbnail refresh dispatch failed', [
                'track_id' => $track->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private static function handleYoutubeSearchQuery(TelegramServiceInterface $telegramService, YoutubeVideo|string $youtubeVideo): void
    {
        if (is_string($youtubeVideo)) {
            $youtubeVideoData = $telegramService->collectYoutubeMetadata($youtubeVideo);

            $youtubeVideo = YoutubeVideo::createFor($youtubeVideoData);
        }

        self::answerInlineQueryYoutube($youtubeVideo);
    }

    public static function answerInlineQueryYoutube(YoutubeVideo $youtubeVideo): bool|FailResult
    {
        $formats = $youtubeVideo->formats;
        $multiAudio = $formats->pluck('audio_language')->filter()->unique()->count() > 1;
        $results = $formats
            ->map(fn (YoutubeVideoFormat $format) => self::resolveInlineQueryResultYoutube($format, $multiAudio))
            ->take(50)
            ->values()
            ->all();

        return app(InlineAnswer::class)->send(
            inlineQueryId: Extrasense::update()->inlineQuery->id,
            results: $results,
            cacheTime: 5,
            isPersonal: true,
            button: new InlineQueryResultsButton('@'.Extrasense::profile()->username, startParameter: 'add'),
        );
    }

    public static function resolveInlineQueryResultYoutube(YoutubeVideoFormat $videoFormat, bool $multiAudio = false): InlineQueryResult
    {
        $resolution = (string) $videoFormat->resolution;
        if ($resolution === 'audio only') {
            $resolution = __('telegram.youtube.audio.only');
        } else {
            $resolution = explode('x', $resolution)[0].'p';
        }
        $audioSuffix = $multiAudio ? $videoFormat->audioDisplayLabel() : null;
        $title = $resolution.($audioSuffix !== null ? ' · '.$audioSuffix : '');

        if ($videoFormat->file_id) {
            if ($videoFormat->resolution === 'audio only') {
                return new InlineQueryResultCachedAudio(
                    id: 'youtube_link_format_'.$videoFormat->id,
                    audioFileId: $videoFormat->file_id,
                    caption: '@'.Extrasense::profile()->username,
                    replyMarkup: (new TrackInlineKeyboardFactory)->make([
                        'song_url' => Extrasense::update()->inlineQuery->query,
                        'cover_url' => $videoFormat->video->thumbnail,
                    ])->build(),
                );
            } else {
                return new InlineQueryResultCachedVideo(
                    id: 'youtube_link_format_'.$videoFormat->id,
                    videoFileId: $videoFormat->file_id,
                    title: $videoFormat->video->title.($audioSuffix !== null ? ' · '.$audioSuffix : ''),
                    description: $multiAudio ? $resolution : null,
                    caption: '@'.Extrasense::profile()->username,
                    replyMarkup: (new TrackInlineKeyboardFactory)->make([
                        'song_url' => Extrasense::update()->inlineQuery->query,
                        'cover_url' => $videoFormat->video->thumbnail,
                    ])->build(),
                );
            }
        } else {
            return new InlineQueryResultArticle(
                id: 'youtube_link_format_'.$videoFormat->id,
                title: $title,
                inputMessageContent: new InputTextMessageContent(
                    __('telegram.soundcloud.inline.chosen.initial')
                ),
                replyMarkup: (new TrackInlineKeyboardFactory)->make([
                    'song_url' => $videoFormat->video->url(),
                    'cover_url' => $videoFormat->video->thumbnail,
                ])->build(),
            );
        }
    }
}
