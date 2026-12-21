<?php

declare(strict_types=1);

namespace App\Jobs\Telegram\Generic;

use App\Exceptions\TooLargeFileForDownloadException;
use App\Services\YtDlp\Generic\GenericMediaService;
use App\Telegram\Keyboards\Inline\Generic\GenericMediaKeyboardFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\Update\Update;

class PrepareGenericMediaJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public Update $context,
        public string $url,
    ) {}

    public function handle(): void
    {
        Extrasense::imaginate($this->context, function (): void {
            $this->applyUserLocale();
            $status = SpiritBox::replyMessage(__('telegram.generic.status.metadata'));
            if ($status instanceof FailResult) {
                report(new \RuntimeException('Telegram rejected generic status message: '.($status->description ?? 'unknown error')));

                return;
            }

            $chatId = $status->chat->id;
            $messageId = $status->messageId;

            try {
                $service = app(GenericMediaService::class);
                $metadata = $service->extract($this->url);
                $media = $service->persist($metadata);
                $text = $service->caption($media, Extrasense::profile()->username ?: null)
                    ."\n\n".__('telegram.generic.choose_format');

                SpiritBox::editMessageText(
                    text: $text,
                    chatId: $chatId,
                    messageId: $messageId,
                    replyMarkup: app(GenericMediaKeyboardFactory::class)->formatKeyboard($media),
                );
            } catch (\Throwable $e) {
                report($e);
                $error = $e instanceof TooLargeFileForDownloadException
                    ? __('telegram.generic.error_large')
                    : __('telegram.generic.error');
                try {
                    SpiritBox::editMessageText(text: $error, chatId: $chatId, messageId: $messageId);
                } catch (\Throwable $editException) {
                    report($editException);
                }
            }
        });
    }

    private function applyUserLocale(): void
    {
        try {
            $user = Auth::guard('telegram')->user();
            if ($user !== null) {
                app()->setLocale($user->language_code ?: 'en');
            }
        } catch (\Throwable) {
            // Keep the default locale when the update context has no persisted user yet.
        }
    }
}
