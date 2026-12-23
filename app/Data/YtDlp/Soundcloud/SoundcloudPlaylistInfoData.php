<?php

declare(strict_types=1);

namespace App\Data\YtDlp\Soundcloud;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class SoundcloudPlaylistInfoData extends Data
{
    public function __construct(
        public string $title,
        public string $uploader = 'Unknown',
        public string $webpage_url = '',
        /** @var DataCollection<SoundcloudTrackInfoData> */
        #[DataCollectionOf(SoundcloudTrackInfoData::class)]
        public ?DataCollection $tracks = null,
        public ?int $available = null,
    ) {}
}
