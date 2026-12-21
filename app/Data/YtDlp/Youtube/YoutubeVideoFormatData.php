<?php

declare(strict_types=1);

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
        public ?string $vcodec = null,
        public ?string $acodec = null,
        public ?string $language = null,
        public ?int $language_preference = null,
        public ?string $format_note = null,
        public ?string $audio_language = null,
        public ?string $audio_label = null,
        public bool $audio_is_original = false,
    ) {}

    public function audioDisplayLabel(): ?string
    {
        if ($this->audio_language === null && $this->audio_label === null) {
            return null;
        }

        $label = $this->audio_label ?: strtoupper((string) $this->audio_language);
        if ($this->audio_is_original) {
            $label .= ' · '.__('telegram.youtube.audio.original');
        }

        return $label !== '' ? $label : null;
    }
}
