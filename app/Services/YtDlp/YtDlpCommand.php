<?php

declare(strict_types=1);

namespace App\Services\YtDlp;

final class YtDlpCommand
{
    public function __construct(
        public readonly array $command,
        private ?string $temporaryCookies = null,
    ) {}

    public function cleanup(): void
    {
        if ($this->temporaryCookies !== null) {
            @unlink($this->temporaryCookies);
            $this->temporaryCookies = null;
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }
}
