<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Generic\Buttons;

use App\Jobs\Telegram\Generic\DownloadGenericMediaJob;
use App\Models\GenericMediaFormat;
use Lowel\Telepath\Core\Router\Keyboard\Buttons\Inline\AbstractCallbackButton;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;

class DownloadGenericFormatButton extends AbstractCallbackButton
{
    public function __construct(public ?GenericMediaFormat $format = null) {}

    public function handle(): void
    {
        $format = GenericMediaFormat::with('media')->find((int) $this->resolveCallbackData());
        if ($format === null) {
            SpiritBox::answerCallbackQuery(text: __('telegram.generic.error'));

            return;
        }

        SpiritBox::editMessageText(text: __('telegram.generic.status.download'));
        DownloadGenericMediaJob::dispatch(Extrasense::update(), $format)->onQueue('downloads');
    }

    public function getCallbackData(): string
    {
        return $this->format !== null ? (string) $this->format->id : '';
    }

    public function getText(): string
    {
        return $this->format !== null ? $this->format->label : 'Download';
    }
}
