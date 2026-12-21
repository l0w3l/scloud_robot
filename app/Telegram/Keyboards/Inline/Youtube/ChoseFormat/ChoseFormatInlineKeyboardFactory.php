<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Youtube\ChoseFormat;

use App\Data\YtDlp\Youtube\YoutubeVideoData;
use App\Models\YoutubeVideo;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\Buttons\ChooseYoutubeAudioButton;
use App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\Buttons\UploadChosenFormatButton;
use Lowel\Telepath\Core\Router\Keyboard\InlineKeyboardBuilder;
use Lowel\Telepath\Core\Router\Keyboard\KeyboardBuilderInterface;
use Lowel\Telepath\Core\Router\Keyboard\KeyboardFactoryInterface;

class ChoseFormatInlineKeyboardFactory implements KeyboardFactoryInterface
{
    public function fromVideo(YoutubeVideoData|YoutubeVideo $video): InlineKeyboardBuilder
    {
        $builder = new InlineKeyboardBuilder;
        $formats = collect($video->formats);
        $groups = $formats
            ->filter(fn ($format) => $format->audio_language !== null)
            ->groupBy('audio_language');

        if ($groups->count() > 1) {
            $originalKey = (string) $groups->keys()->first();
            foreach ($formats as $format) {
                if ($format->audio_language !== null && $format->audio_is_original) {
                    $originalKey = (string) $format->audio_language;
                    break;
                }
            }
            $visible = $formats
                ->filter(fn ($format) => $format->audio_language === $originalKey || $format->audio_language === null)
                ->values();

            foreach ($visible as $format) {
                $builder->column(new UploadChosenFormatButton($video, $format));
            }

            $representative = $visible->first(fn ($format) => $format->audio_is_original) ?? $visible->first();
            $builder->row(new ChooseYoutubeAudioButton(
                $video->youtube_id,
                null,
                $representative?->audioDisplayLabel(),
            ));

            return $builder;
        }

        foreach ($formats as $format) {
            $builder->column(new UploadChosenFormatButton($video, $format));
        }

        return $builder;
    }

    public function make(): KeyboardBuilderInterface
    {
        $builder = new InlineKeyboardBuilder;

        return $builder->row(new UploadChosenFormatButton);
    }
}
