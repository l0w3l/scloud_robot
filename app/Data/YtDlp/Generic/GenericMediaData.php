<?php

declare(strict_types=1);

namespace App\Data\YtDlp\Generic;

final readonly class GenericMediaData
{
    /**
     * @param  GenericFormatData[]  $formats
     */
    public function __construct(
        public string $sourceUrl,
        public string $webpageUrl,
        public string $extractor,
        public string $mediaId,
        public string $title,
        public ?string $uploader,
        public ?int $duration,
        public ?string $thumbnail,
        public bool $isLive,
        public array $formats,
    ) {}
}
