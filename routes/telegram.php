<?php

declare(strict_types=1);

use App\Telegram\Handlers\DownloadGenericMediaHandler;
use App\Telegram\Handlers\DownloadSoundcloudTrackHandler;
use App\Telegram\Handlers\DownloadTiktokHandler;
use App\Telegram\Handlers\DownloadYoutubeHandler;
use App\Telegram\Handlers\Inline\ChosenGenericLinkResultHandler;
use App\Telegram\Handlers\Inline\ChosenSearchTrackResultHandler;
use App\Telegram\Handlers\Inline\ChosenTiktokLinkResultHandler;
use App\Telegram\Handlers\Inline\ChosenTrackResultHandler;
use App\Telegram\Handlers\Inline\ChosenYoutubeLinkResultHandler;
use App\Telegram\Handlers\Inline\SearchTracksHandler;
use App\Telegram\Handlers\StartCommandHandler;
use App\Telegram\Keyboards\Inline\Generic\Buttons\DownloadGenericFormatButton;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons\CancelSoundcloudPlaylistButton;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons\ConfirmSoundcloudPlaylistButton;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\Buttons\ChooseYoutubeAudioButton;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\Buttons\UploadChosenFormatButton;
use App\Telegram\Middlewares\AuthMiddleware;
use Lowel\Telepath\Facades\Telepath;
use Lowel\Telepath\Http\Middlewares\ErrorHandlers\ErrorReportMiddleware;

Telepath::group(['middleware' => [AuthMiddleware::class]], function () {
    Telepath::onCommand([StartCommandHandler::class, '__invoke'], 'start(?:@[A-Za-z0-9_]+)?(?:\s.*)?');
    Telepath::onMessage([DownloadSoundcloudTrackHandler::class, '__invoke'], '.*https://(?:on\.)?soundcloud\.com/.*');
    Telepath::onMessage([DownloadYoutubeHandler::class, '__invoke'], '(?:https?://)?(?:(?:www|m|music)\.)?(?:youtube\.com|youtu\.be)/.*');
    Telepath::onMessage([DownloadTiktokHandler::class, '__invoke'], '.*https?://(?:www\.|m\.|vm\.|vt\.)?tiktok\.com/.*');
    Telepath::onMessage([DownloadGenericMediaHandler::class, '__invoke'], '.*https?://\S+.*');
    Telepath::onInlineQuery([SearchTracksHandler::class, '__invoke'])
        ->withoutMiddleware(ErrorReportMiddleware::class);
    Telepath::onInlineQueryChosenResult([ChosenTrackResultHandler::class, '__invoke'], 'soundcloud_tracks_.*');
    Telepath::onInlineQueryChosenResult([ChosenSearchTrackResultHandler::class, '__invoke'], 'soundcloud_search_tracks_.*');
    Telepath::onInlineQueryChosenResult([ChosenYoutubeLinkResultHandler::class, '__invoke'], 'youtube_link_format_.*');
    Telepath::onInlineQueryChosenResult([ChosenTiktokLinkResultHandler::class, '__invoke'], 'tiktok_download_[a-f0-9]{48}');
    Telepath::onInlineQueryChosenResult([ChosenGenericLinkResultHandler::class, '__invoke'], 'generic_(?:video|audio)_[a-f0-9]{40}');
    Telepath::button(ChooseYoutubeAudioButton::class);
    Telepath::button(UploadChosenFormatButton::class);
    Telepath::button(DownloadGenericFormatButton::class);
    Telepath::button(ConfirmSoundcloudPlaylistButton::class);
    Telepath::button(CancelSoundcloudPlaylistButton::class);
});
