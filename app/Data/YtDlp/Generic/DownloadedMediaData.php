<?php

declare(strict_types=1);

namespace App\Data\YtDlp\Generic;

final readonly class DownloadedMediaData
{
    public function __construct(
        public string $path,
        public string $kind,
        public string $ext,
        public int $filesize,
    ) {}
}
