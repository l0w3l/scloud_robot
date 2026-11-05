<?php

declare(strict_types=1);

return [
    'tiktok' => ['inline' => ['title' => 'Download TikTok video', 'description' => 'Select this result to download and send a video up to 50 MB.', 'loading' => 'Downloading TikTok video…'], 'error' => 'Could not download TikTok video. Check the link: the video must be public and under 50 MB.'],
    'commands' => [
        'start' => <<<'EOT'
Hello! 👋
I'm @scloud_robot — your assistant for finding and downloading tracks.

You can also send YouTube and TikTok video links in private messages.

What I can do:

🔗 Download by link
Send me a track link in private messages and I’ll download it for you.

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
    'youtube' => [
        'handlers' => [
            'link' => [
                'error' => 'Unexpected error occurred :( dev was notifed about problem',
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
