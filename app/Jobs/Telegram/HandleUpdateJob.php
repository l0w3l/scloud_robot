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
        $dispatcher->dispatch(Update::fromJson($this->json));
    }
}
