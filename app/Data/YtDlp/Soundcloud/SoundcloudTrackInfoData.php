<?php

declare(strict_types=1);

namespace App\Data\YtDlp\Soundcloud;

use Spatie\LaravelData\Attributes\Computed;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class SoundcloudTrackInfoData extends Data
{
    #[Computed]
    public int $soundcloud_id;

    public function __construct(
        int $id,
        public ?string $uploader = null,
        public ?int $uploader_id = null,
        public ?int $timestamp = null,
        public ?string $title = null,
        public ?string $track = null,
        public ?string $description = null,
        /** @var DataCollection<SoundcloudThumbnailData> */
        #[DataCollectionOf(SoundcloudThumbnailData::class)]
        public ?DataCollection $thumbnails = null,
        public ?float $duration = null,
        /** @var string[] */
        public ?array $genres = null,
        /** @var string[] */
        public ?array $tags = null,
        /** @var string[] */
        public ?array $artists = null,
        /** @var DataCollection<SoundcloudFormatData> */
        #[DataCollectionOf(SoundcloudFormatData::class)]
        public ?DataCollection $formats = null,
        public string $webpage_url = '',
        public string $page_url = '',
        public string $short_url = '',
    ) {
        $this->soundcloud_id = $id;
    }
}
