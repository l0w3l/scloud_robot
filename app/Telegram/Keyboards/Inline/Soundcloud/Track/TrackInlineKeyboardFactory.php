<?php

declare(strict_types=1);

namespace App\Telegram\Keyboards\Inline\Soundcloud\Track;

use App\Telegram\Keyboards\Inline\Soundcloud\Track\Buttons\CoverUrlInlineButton;
use App\Telegram\Keyboards\Inline\Soundcloud\Track\Buttons\PageUrlInlineButton;
use Lowel\Telepath\Core\Router\Keyboard\InlineKeyboardBuilder;
use Lowel\Telepath\Core\Router\Keyboard\KeyboardBuilderInterface;
use Lowel\Telepath\Core\Router\Keyboard\KeyboardFactoryInterface;

class TrackInlineKeyboardFactory implements KeyboardFactoryInterface
{
    public function make(array $args = []): KeyboardBuilderInterface
    {
        $builder = new InlineKeyboardBuilder;

        return $builder->row(
            CoverUrlInlineButton::make()->setUrl($args['cover_url'] ?? $args['song_url']),
            PageUrlInlineButton::make()->setUrl($args['song_url']),
        );
    }
}
