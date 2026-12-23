<?php

declare(strict_types=1);

return [
    'common' => ['busy' => 'This file is already downloading. Please wait a little and try again.'],
    'tiktok' => ['inline' => ['title' => 'Download TikTok video', 'description' => 'Select this result to download and send a video up to 50 MB.', 'loading' => 'Downloading TikTok video…'], 'error' => 'Could not download TikTok video. Check the link: the video must be public and under 50 MB.'],
    'generic' => [
        'status' => ['metadata' => 'Collecting metadata…', 'download' => 'Downloading…'],
        'choose_format' => 'Choose a format:',
        'source' => 'Open source',
        'error' => 'Could not download media. Check the link: the file must be public and under 50 MB.',
        'error_large' => 'The file is larger than 50 MB and cannot be sent.',
        'inline' => [
            'video_title' => 'Download media',
            'video_description' => 'Video or photo up to 50 MB from {host}',
            'audio_title' => 'Download audio (MP3)',
            'audio_description' => 'Extract audio up to 50 MB',
            'loading' => 'Downloading media…',
        ],
    ],
    'commands' => [
        'start' => <<<'EOT'
Hello! 👋
I'm @scloud_robot — your assistant for finding and downloading tracks.

You can also send YouTube, TikTok, Instagram, X (Twitter) and other yt-dlp-supported links in private messages or inline mode.

What I can do:

🔗 Download by link
Send me a SoundCloud track or playlist link in private messages and I’ll download it for you.

🔎 Inline search & download
Type in any chat:
@scloud_robot track name or link
and choose the track you want.

Enjoy the music! 🎧
EOT
    ],
    'soundcloud' => [
        'protected' => 'This track is DRM protected and cannot be downloaded by the bot. Please choose another track.',
        'handlers' => [
            'link' => [
                'error' => 'Could not download the track. Check the link and try again later.',
                'error_large' => 'File too heavy and cannot be downloaded',
                'metadata' => 'Initialize...',
                'download' => 'Download...',
                'extract' => 'Extracting...',
                'thumnail' => 'Thumnails...',
            ],
        ],
        'inline' => [
            'chosen' => [
                'initial' => 'Initialization...',
                'metadata' => 'Collecting metadata...',
                'thumnail' => 'Thumnails...',
                'error' => 'Download failed',
                'download' => 'Downloading...',
                'extract' => 'Extracting...',
            ],
        ],
        'playlist' => [
            'metadata' => 'Checking playlist…',
            'error' => 'Could not fetch the playlist. Check the link and try again later.',
            'empty' => 'There are no playable tracks in this playlist.',
            'profile' => [
                'metadata' => 'Checking profile…',
                'error' => 'Could not fetch the profile tracks. Check the link and try again later.',
                'empty' => 'There are no playable tracks on this profile.',
                'question' => 'Download tracks from this profile?',
                'cancelled' => 'Profile download cancelled.',
            ],
            'kind' => 'Playlist',
            'kind_profile' => 'Profile',
            'confirm' => [
                'title' => ':kind «:title»',
                'uploader' => 'By: :uploader',
                'tracks' => 'Tracks to download: :count',
                'limited' => ':available available — downloading the first :count (limit).',
                'preview' => 'Starting with:',
                'more' => 'and :count more…',
                'question' => 'Download this playlist?',
                'confirm_button' => 'Download :count',
                'confirm_button_generic' => 'Download',
                'cancel_button' => '✖️ Cancel',
                'starting' => 'Starting download…',
                'cancelled' => 'Playlist download cancelled.',
                'cancelled_toast' => 'Cancelled',
                'expired' => 'This button has expired — send the playlist link again.',
                'foreign' => 'This playlist belongs to another user.',
                'already' => 'The download is already starting.',
                'started_toast' => 'Here we go! 🔥',
            ],
            'progress' => [
                'title' => ':kind «:title»',
                'tracks' => 'Tracks',
                'pending' => 'Queued: :count',
                'finished' => 'Done: :done of :total',
                'skipped' => 'skipped :count',
            ],
            'track' => [
                'metadata' => 'Collecting metadata',
                'download' => 'Downloading',
                'extract' => 'Converting to MP3',
                'metadata_write' => 'Writing metadata',
                'done' => 'Done',
                'error' => 'Error',
                'error_large' => 'File too large',
                'protected' => 'DRM — skipped',
                'busy' => 'Already downloading',
            ],
        ],
    ],
    'youtube' => [
        'audio' => [
            'choose' => 'Choose language',
            'original' => 'original',
            'only' => 'Audio',
        ],
        'handlers' => [
            'link' => [
                'error' => 'Could not fetch YouTube data. Check the link or try again later.',
                'unavailable' => 'The YouTube video is unavailable: deleted, private or region-restricted.',
                'restricted' => 'YouTube requires sign-in or bot verification. Try another video or configure cookies/PO tokens.',
                'error_large' => 'File too heavy and cannot be downloaded',
                'metadata' => 'Initialize...',
                'download' => 'Download...',
                'extract' => 'Extracting...',
                'thumnail' => 'Thumnails...',
            ],
        ],
        'inline' => [
            'chosen' => [
                'initial' => 'Initialization...',
                'metadata' => 'Collecting metadata...',
                'thumnail' => 'Thumnails...',
                'error' => 'Download failed',
                'download' => 'Downloading...',
                'extract' => 'Extracting...',
            ],
        ],
    ],
];
