<?php

namespace App\Jobs\Telegram\Tiktok;

use App\Services\YtDlp\Tiktok\TiktokService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\Update\Update;

class UploadTiktokJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 660;

    public function __construct(public Update $context, public string $url) {}

    public function handle(TiktokService $service): void
    {
        Extrasense::imaginate($this->context, function () use ($service) {
            $directory = storage_path('app/tiktok/'.Str::uuid());
            try {
                File::ensureDirectoryExists($directory);
                $path = $service->download($this->url, $directory);
                SpiritBox::sendVideo(video: InputFile::fromLocalFile($path), supportsStreaming: true);
            } catch (\Throwable $e) {
                report($e);
                SpiritBox::replyMessage(text: __('telegram.tiktok.error'));
            } finally {
                File::deleteDirectory($directory);
            }
        });
    }
}
