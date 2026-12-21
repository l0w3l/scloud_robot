<?php

declare(strict_types=1);

namespace App\Data\YtDlp\Soundcloud;

use Spatie\LaravelData\Data;

class SoundcloudFormatData extends Data
{
    public function __construct(
        public ?string $format_id = null,
        public ?string $url = null,
        public ?string $protocol = null,
        public ?int $quality = null,
        public ?int $filesize_approx = null,
        public ?string $format = null,
    ) {}
}
