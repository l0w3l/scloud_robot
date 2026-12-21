<?php

declare(strict_types=1);

namespace App\Data\YtDlp\Generic;

final readonly class GenericFormatData
{
    public function __construct(
        public string $kind,
        public string $label,
        public string $selector,
        public ?int $filesize = null,
        public ?int $width = null,
        public ?int $height = null,
        public ?string $ext = null,
    ) {}

    public function key(): string
    {
        return hash('sha256', $this->kind.'|'.$this->selector);
    }
}
