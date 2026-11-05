<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Soundcloud\Track\Buttons;

use Lowel\Telepath\Core\Router\Keyboard\Buttons\Inline\AbstractUrlButton;

class CoverUrlInlineButton extends AbstractUrlButton
{
    public function getText(): string
    {
        return '🖼';
    }
}
