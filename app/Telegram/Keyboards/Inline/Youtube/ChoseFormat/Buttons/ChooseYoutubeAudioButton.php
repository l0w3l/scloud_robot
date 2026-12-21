<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\Buttons;

use App\Models\YoutubeVideo;
use Lowel\Telepath\Core\Router\Keyboard\Buttons\Inline\AbstractCallbackButton;
use Lowel\Telepath\Core\Router\Keyboard\InlineKeyboardBuilder;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;

class ChooseYoutubeAudioButton extends AbstractCallbackButton
{
    public function __construct(
        public string $videoId = '',
        public ?string $audioLanguage = null,
        public ?string $label = null,
        public bool $original = false,
    ) {}

    public function handle(): void
    {
        $parts = explode('|||', $this->resolveCallbackData(), 2);
        $videoId = $parts[0];
        $language = $parts[1] ?? null;
        if ($language === '') {
            $language = null;
        }

        $video = YoutubeVideo::with('formats')->where('youtube_id', $videoId)->first();
        if ($video === null) {
            SpiritBox::answerCallbackQuery(text: __('telegram.youtube.handlers.link.error'));

            return;
        }

        $builder = new InlineKeyboardBuilder;

        if ($language !== null) {
            $formats = $video->formats
                ->filter(fn ($format) => $format->audio_language === $language || $format->audio_language === null)
                ->values();
            if ($formats->isEmpty()) {
                SpiritBox::answerCallbackQuery(text: __('telegram.youtube.handlers.link.error'));

                return;
            }

            foreach ($formats as $format) {
                $builder->column(new UploadChosenFormatButton($video, $format));
            }

            $representative = $formats->first(fn ($format) => $format->audio_label !== null) ?? $formats->first();
            $builder->row(new ChooseYoutubeAudioButton(
                $video->youtube_id,
                null,
                $representative->audioDisplayLabel(),
            ));
        } else {
            $groups = $video->formats
                ->filter(fn ($format) => $format->audio_language !== null)
                ->groupBy('audio_language')
                ->sortBy(fn ($formats) => $formats->first()->audio_is_original ? 0 : 1);

            if ($groups->count() <= 1) {
                foreach ($video->formats as $format) {
                    $builder->column(new UploadChosenFormatButton($video, $format));
                }
            } else {
                foreach ($groups as $groupLanguage => $formats) {
                    $representative = $formats->first();
                    $builder->column(new ChooseYoutubeAudioButton(
                        $video->youtube_id,
                        (string) $groupLanguage,
                        $representative->audio_label,
                        (bool) $representative->audio_is_original,
                    ));
                }
            }
        }

        $result = SpiritBox::editMessageReplyMarkup(replyMarkup: $builder->build());
        if ($result instanceof FailResult
            && ! str_contains($result->description ?? '', 'message is not modified')) {
            logger()->debug('YouTube audio menu update failed', ['error' => $result->description]);
        }
    }

    public function getCallbackData(): string
    {
        return $this->videoId.($this->audioLanguage !== null ? '|||'.$this->audioLanguage : '');
    }

    public function getText(): string
    {
        if ($this->audioLanguage === null) {
            return '🌐 '.($this->label ?: __('telegram.youtube.audio.choose'));
        }

        $label = $this->label ?: strtoupper((string) $this->audioLanguage);
        if ($this->original) {
            $label .= ' · '.__('telegram.youtube.audio.original');
        }

        return '🎧 '.$label;
    }
}
