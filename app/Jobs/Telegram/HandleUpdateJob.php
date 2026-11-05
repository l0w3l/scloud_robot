<?php

namespace App\Jobs\Telegram;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Lowel\Telepath\Core\Router\TelegramDispatcher;
use Phptg\BotApi\Type\Update\Update;

class HandleUpdateJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $json) {}

    public function handle(TelegramDispatcher $dispatcher): void
    {
        $update = Update::fromJson($this->json);
        // Drain legacy jobs without replaying query IDs that expired while queued.
        if ($update->inlineQuery === null) {
            $dispatcher->dispatch($update);
        }
    }
}
