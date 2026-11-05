<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use Lowel\Telepath\Facades\SpiritBox;

class StartCommandHandler
{
    public function __invoke(): void
    {
        SpiritBox::sendMessage(__('telegram.commands.start'));
    }
}
