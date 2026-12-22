<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Helpers\TelegramEmoji;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InlineKeyboardMarkup;
use Phptg\BotApi\Type\Message;

class SoundcloudPlaylistPresenter
{
    private const BAR_SEGMENTS = 10;

    private const CUSTOM_EMOJI_DISABLED_KEY = 'telegram:custom_emoji_disabled';

    public function customEmojiEnabled(): bool
    {
        return (bool) config('services.telegram.custom_emoji', true)
            && Cache::get(self::CUSTOM_EMOJI_DISABLED_KEY) !== true;
    }

    public function isCustomEmojiError(FailResult $result): bool
    {
        $description = strtolower($result->description ?? '');

        return str_contains($description, 'custom emoji')
            || str_contains($description, 'custom_emoji')
            || str_contains($description, 'tg-emoji');
    }

    public function disableCustomEmoji(FailResult $result): void
    {
        Cache::put(self::CUSTOM_EMOJI_DISABLED_KEY, true, now()->addDay());

        Log::warning('Telegram rejected custom emoji, falling back to plain emoji', [
            'error' => $result->description ?? null,
        ]);
    }

    /**
     * @param  callable(bool): string  $renderText
     * @param  (callable(bool): (?InlineKeyboardMarkup))|null  $renderMarkup
     */
    public function reply(callable $renderText, ?callable $renderMarkup = null): Message|FailResult
    {
        $custom = $this->customEmojiEnabled();
        $markup = $renderMarkup !== null ? $renderMarkup($custom) : null;
        $result = SpiritBox::replyMessage(text: $renderText($custom), replyMarkup: $markup);

        if ($result instanceof FailResult && $this->isCustomEmojiError($result)) {
            $this->disableCustomEmoji($result);
            $result = SpiritBox::replyMessage(
                text: $renderText(false),
                replyMarkup: $renderMarkup !== null ? $renderMarkup(false) : null,
            );
        }

        return $result;
    }

    /**
     * @param  callable(bool): string  $renderText
     * @param  (callable(bool): (?InlineKeyboardMarkup))|null  $renderMarkup
     */
    public function edit(int $chatId, int $messageId, callable $renderText, ?callable $renderMarkup = null): ?FailResult
    {
        try {
            $custom = $this->customEmojiEnabled();
            $result = SpiritBox::editMessageText(
                text: $renderText($custom),
                chatId: $chatId,
                messageId: $messageId,
                replyMarkup: $renderMarkup !== null ? $renderMarkup($custom) : null,
            );

            if ($result instanceof FailResult && $this->isCustomEmojiError($result)) {
                $this->disableCustomEmoji($result);
                $result = SpiritBox::editMessageText(
                    text: $renderText(false),
                    chatId: $chatId,
                    messageId: $messageId,
                    replyMarkup: $renderMarkup !== null ? $renderMarkup(false) : null,
                );
            }

            if ($result instanceof FailResult && ! str_contains($result->description ?? '', 'message is not modified')) {
                Log::debug('SoundCloud playlist message update failed', [
                    'error' => $result->description ?? null,
                ]);
            }

            return $result instanceof FailResult ? $result : null;
        } catch (\Throwable $e) {
            Log::debug('SoundCloud playlist message update failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    public function notice(?string $customEmojiId, string $emoji, string $text, bool $custom, bool $bold = false): string
    {
        $prefix = TelegramEmoji::tag($customEmojiId, $emoji, $custom);

        return $prefix.' '.($bold ? '<b>'.e($text).'</b>' : e($text));
    }

    /**
     * @param  array{title?: string, uploader?: string, available?: int, total?: int, tracks?: array<int, array{url?: string, title?: string}>}  $payload
     */
    public function confirmation(array $payload, bool $custom): string
    {
        $title = (string) ($payload['title'] ?? '');
        $uploader = (string) ($payload['uploader'] ?? '');
        $total = (int) ($payload['total'] ?? count($payload['tracks'] ?? []));
        $available = (int) ($payload['available'] ?? $total);

        $lines = [
            TelegramEmoji::tag(TelegramEmoji::MUSIC_ID, '🎵', $custom).' <b>'.e(__('telegram.soundcloud.playlist.confirm.title', ['title' => $title])).'</b>',
        ];

        if ($uploader !== '') {
            $lines[] = '👤 '.e(__('telegram.soundcloud.playlist.confirm.uploader', ['uploader' => $uploader]));
        }

        $lines[] = '';
        $lines[] = TelegramEmoji::tag(TelegramEmoji::NOTES_ID, '🎶', $custom).' '.e(__('telegram.soundcloud.playlist.confirm.tracks', ['count' => $total]));

        if ($available > $total) {
            $lines[] = TelegramEmoji::tag(TelegramEmoji::BOLT_ID, '⚡', $custom).' '.e(__('telegram.soundcloud.playlist.confirm.limited', [
                'available' => $available,
                'count' => $total,
            ]));
        }

        $preview = array_slice($payload['tracks'] ?? [], 0, 3);
        if ($preview !== []) {
            $lines[] = '';
            $lines[] = TelegramEmoji::tag(TelegramEmoji::MUSIC_ID, '🎼', $custom).' <b>'.e(__('telegram.soundcloud.playlist.confirm.preview')).'</b>';
            foreach ($preview as $item) {
                $lines[] = '• '.e((string) ($item['title'] ?? ''));
            }
            $rest = $total - count($preview);
            if ($rest > 0) {
                $lines[] = '… '.e(__('telegram.soundcloud.playlist.confirm.more', ['count' => $rest]));
            }
        }

        $lines[] = '';
        $lines[] = TelegramEmoji::tag(TelegramEmoji::FIRE_ID, '🔥', $custom).' <b>'.e(__('telegram.soundcloud.playlist.confirm.question')).'</b>';

        return implode("\n", $lines);
    }

    public function queued(string $playlistTitle, int $total, bool $custom): string
    {
        $lines = [
            TelegramEmoji::tag(TelegramEmoji::MUSIC_ID, '🎵', $custom).' <b>'.e(__('telegram.soundcloud.playlist.progress.title', ['title' => $playlistTitle])).'</b>',
            '',
            $this->progressBar(1, max(1, $total), 0, true),
            '',
            TelegramEmoji::tag(TelegramEmoji::FIRE_ID, '🔥', $custom).' '.e(__('telegram.soundcloud.playlist.confirm.starting')),
        ];

        return implode("\n", $lines);
    }

    public function progress(
        string $playlistTitle,
        string $trackTitle,
        int $position,
        int $total,
        string $state,
        bool $custom,
        ?int $percent = null,
        bool $finished = false,
    ): string {
        [$emojiId, $emoji, $stateLabel] = $this->stateMeta($state);
        $percent = $percent !== null ? max(0, min(100, $percent)) : null;
        $stateLine = TelegramEmoji::tag($emojiId, $emoji, $custom).' '.e($stateLabel);
        if ($percent !== null && ! $finished) {
            $stateLine .= ' · '.$percent.'%';
        }

        $lines = [
            TelegramEmoji::tag(TelegramEmoji::MUSIC_ID, '🎵', $custom).' <b>'.e(__('telegram.soundcloud.playlist.progress.title', ['title' => $playlistTitle])).'</b>',
            '',
            $this->progressBar($position, $total, $percent, $finished),
            '',
            '🎧 <b>'.e($trackTitle).'</b>',
            $stateLine,
        ];

        return implode("\n", $lines);
    }

    private function progressBar(int $position, int $total, ?int $percent, bool $finished): string
    {
        $total = max(1, $total);
        $position = max(1, min($position, $total));
        $within = $finished ? 1.0 : max(0.0, min(1.0, ($percent ?? 0) / 100));
        $progress = max(0.0, min(1.0, (($position - 1) + $within) / $total));
        $filled = (int) round($progress * self::BAR_SEGMENTS);
        if ($progress > 0.0 && $filled === 0) {
            $filled = 1;
        }
        $bar = str_repeat('▰', $filled).str_repeat('▱', self::BAR_SEGMENTS - $filled);
        $percentLabel = (int) round($progress * 100);

        return '<code>'.$bar.'</code> <b>'.$position.'/'.$total.'</b> · '.$percentLabel.'%';
    }

    /**
     * @return array{0: ?string, 1: string, 2: string}
     */
    private function stateMeta(string $state): array
    {
        return match ($state) {
            'metadata' => [TelegramEmoji::SEARCH_ID, '🔎', __('telegram.soundcloud.playlist.track.metadata')],
            'download' => [TelegramEmoji::BOLT_ID, '⚡', __('telegram.soundcloud.playlist.track.download')],
            'extract' => [TelegramEmoji::NOTES_ID, '🎶', __('telegram.soundcloud.playlist.track.extract')],
            'metadata_write' => [TelegramEmoji::MEMO_ID, '📝', __('telegram.soundcloud.playlist.track.metadata_write')],
            'done' => [TelegramEmoji::CHECK_ID, '✅', __('telegram.soundcloud.playlist.track.done')],
            'protected' => [null, '🛡', __('telegram.soundcloud.playlist.track.protected')],
            'error_large' => [TelegramEmoji::ALERT_ID, '❗️', __('telegram.soundcloud.playlist.track.error_large')],
            'busy' => [null, '⏳', __('telegram.soundcloud.playlist.track.busy')],
            default => [TelegramEmoji::ALERT_ID, '❗️', __('telegram.soundcloud.playlist.track.error')],
        };
    }
}
