<?php

namespace App\Data\YtDlp\Youtube;

use Spatie\LaravelData\Data;

class YoutubeVideoFormatData extends Data
{
    public function __construct(
        public string $format_id,
        public ?int $filesize = null,
        public ?int $width = null,
        public ?int $height = null,
        public ?string $file_id = null,
        public ?string $resolution = null,
        public ?int $filesize_approx = null,
    ) {}
}
