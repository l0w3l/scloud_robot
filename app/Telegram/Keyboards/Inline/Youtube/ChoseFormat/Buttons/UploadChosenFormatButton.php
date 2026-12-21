<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Youtube\ChoseFormat\Buttons;

use App\Data\YtDlp\Youtube\YoutubeVideoData;
use App\Data\YtDlp\Youtube\YoutubeVideoFormatData;
use App\Jobs\Telegram\Youtube\UploadVideoJob;
use App\Models\YoutubeVideo;
use App\Models\YoutubeVideoFormat;
use App\Services\YtDlp\YtDlpServiceFactory;
use Illuminate\Database\Eloquent\Builder;
use Lowel\Telepath\Core\Router\Keyboard\Buttons\Inline\AbstractCallbackButton;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;

class UploadChosenFormatButton extends AbstractCallbackButton
{
    public function __construct(
        public null|YoutubeVideoData|YoutubeVideo $video = null,
        public null|YoutubeVideoFormatData|YoutubeVideoFormat $format = null,
    ) {}

    public function handle(YtDlpServiceFactory $ytDlpServiceFactory): void
    {
        $callbackDataId = $this->getCallbackDataId();

        $data = Extrasense::update()->callbackQuery->data;

        [$videoId, $formatId] = explode('|||', (str_replace($callbackDataId, '', $data)));

        $format = YoutubeVideoFormat::whereFormatId($formatId)
            ->whereHas(
                'video',
                fn (Builder $builder) => $builder->where('youtube_id', $videoId)
            )->first();

        if ($format) {
            if ($format->file_id) {
                $format->send();

                SpiritBox::deleteMessage();
            } else {
                SpiritBox::editMessageText(text: __('telegram.youtube.handlers.link.download'));

                UploadVideoJob::dispatch(Extrasense::update(), $format)->onQueue('downloads');
            }
        } else {
            SpiritBox::answerCallbackQuery(Extrasense::update()->callbackQuery->id, __('telegram.youtube.handlers.link.error'));
        }
    }

    public function getCallbackData(): string
    {
        return $this->video->youtube_id.'|||'.$this->format->format_id;
    }

    public function getText(): string
    {
        $filesize = $this->format->filesize;
        $resolution = $this->format->resolution;

        if ($resolution !== 'audio only') {
            $resolution = explode('x', $resolution)[0].'p';
        }

        return "{$resolution} (~{$this->humanFileSize($filesize)})";
    }

    public function humanFileSize($bytes, $precision = 2)
    {
        if ($bytes === null) {
            return '?';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        $bytes = max((int) $bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= (1 << (10 * $pow));

        return round($bytes, $precision).' '.$units[$pow];
    }
}
