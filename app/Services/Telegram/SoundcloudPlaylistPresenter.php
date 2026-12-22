<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Helpers\TelegramEmoji;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons\CancelSoundcloudPlaylistButton;
use App\Telegram\Keyboards\Inline\Soundcloud\Playlist\Buttons\ConfirmSoundcloudPlaylistButton;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Lowel\Telepath\Facades\Extrasense;
use Lowel\Telepath\Facades\SpiritBox;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\Type\InputRichMessage;
use Phptg\BotApi\Type\Message;
use Phptg\BotApi\Type\ReplyParameters;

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
     * @param  callable(bool): string  $renderHtml
     */
    public function reply(callable $renderHtml): Message|FailResult
    {
        $custom = $this->customEmojiEnabled();
        $result = $this->sendRich($renderHtml($custom));

        if ($result instanceof FailResult && $this->isCustomEmojiError($result)) {
            $this->disableCustomEmoji($result);
            $result = $this->sendRich($renderHtml(false));
        }

        return $result;
    }

    /**
     * @param  callable(bool): string  $renderHtml
     */
    public function edit(int $chatId, int $messageId, callable $renderHtml): ?FailResult
    {
        try {
            $custom = $this->customEmojiEnabled();
            $result = SpiritBox::editMessageText(
                chatId: $chatId,
                messageId: $messageId,
                richMessage: new InputRichMessage(
                    html: $renderHtml($custom),
                    skipEntityDetection: true,
                ),
            );

            if ($result instanceof FailResult && $this->isCustomEmojiError($result)) {
                $this->disableCustomEmoji($result);
                $result = SpiritBox::editMessageText(
                    chatId: $chatId,
                    messageId: $messageId,
                    richMessage: new InputRichMessage(
                        html: $renderHtml(false),
                        skipEntityDetection: true,
                    ),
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
        $body = $bold ? '<b>'.e($text).'</b>' : e($text);

        return '<p>'.$prefix.' '.$body.'</p>';
    }

    /**
     * @param  array{title?: string, uploader?: string, available?: int, total?: int, tracks?: array<int, mixed>}  $payload
     */
    public function confirmation(array $payload, string $token, bool $custom): string
    {
        $title = (string) ($payload['title'] ?? '');
        $uploader = (string) ($payload['uploader'] ?? '');
        $tracks = is_array($payload['tracks'] ?? null) ? array_values($payload['tracks']) : [];
        $total = (int) ($payload['total'] ?? count($tracks));
        $available = (int) ($payload['available'] ?? $total);

        $music = TelegramEmoji::tag(TelegramEmoji::MUSIC_ID, '🎵', $custom);
        $notes = TelegramEmoji::tag(TelegramEmoji::NOTES_ID, '🎶', $custom);
        $bolt = TelegramEmoji::tag(TelegramEmoji::BOLT_ID, '⚡', $custom);
        $fire = TelegramEmoji::tag(TelegramEmoji::FIRE_ID, '🔥', $custom);
        $check = TelegramEmoji::tag(TelegramEmoji::CHECK_ID, '✅', $custom);

        $html = '<h2>'.$music.' <b>'.e(__('telegram.soundcloud.playlist.confirm.title', ['title' => $title])).'</b></h2>';

        if ($uploader !== '') {
            $html .= '<p>👤 '.e(__('telegram.soundcloud.playlist.confirm.uploader', ['uploader' => $uploader])).'</p>';
        }

        $html .= '<p>'.$notes.' '.e(__('telegram.soundcloud.playlist.confirm.tracks', ['count' => $total])).'</p>';

        if ($available > $total) {
            $html .= '<p>'.$bolt.' '.e(__('telegram.soundcloud.playlist.confirm.limited', [
                'available' => $available,
                'count' => $total,
            ])).'</p>';
        }

        $preview = array_slice($tracks, 0, 3);
        if ($preview !== []) {
            $html .= '<hr/><h4>'.$notes.' '.e(__('telegram.soundcloud.playlist.confirm.preview')).'</h4><ol>';
            foreach ($preview as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $itemTitle = e((string) ($item['title'] ?? 'Track'));
                $itemUrl = (string) ($item['url'] ?? '');
                $html .= '<li>'.($itemUrl !== '' ? '<a href="'.e($itemUrl).'">'.$itemTitle.'</a>' : $itemTitle).'</li>';
            }
            $html .= '</ol>';

            $rest = $total - count($preview);
            if ($rest > 0) {
                $html .= '<p>… '.e(__('telegram.soundcloud.playlist.confirm.more', ['count' => $rest])).'</p>';
            }
        }

        $html .= '<blockquote>'.$fire.' <b>'.e(__('telegram.soundcloud.playlist.confirm.question')).'</b></blockquote>';

        $confirmData = e(ConfirmSoundcloudPlaylistButton::getCallbackDataId().$token);
        $cancelData = e(CancelSoundcloudPlaylistButton::getCallbackDataId().$token);
        $html .= '<tg-button-row align="center">'
            .'<tg-button type="callback_data" style="success" data="'.$confirmData.'">'
            .$check.' '.e(__('telegram.soundcloud.playlist.confirm.confirm_button', ['count' => $total]))
            .'</tg-button>'
            .'<tg-button type="callback_data" style="danger" data="'.$cancelData.'">'
            .e(__('telegram.soundcloud.playlist.confirm.cancel_button'))
            .'</tg-button>'
            .'</tg-button-row>';

        return $html;
    }

    /**
     * @param  array{title?: string, total?: int, tracks?: array<int, mixed>}  $run
     */
    public function progress(array $run, bool $custom): string
    {
        $title = (string) ($run['title'] ?? '');
        $tracks = is_array($run['tracks'] ?? null) ? array_values($run['tracks']) : [];
        $total = max(1, count($tracks));

        $finishedCount = 0;
        $doneCount = 0;
        $failedCount = 0;
        $activeIndex = null;
        $active = null;

        foreach ($tracks as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! empty($item['finished'])) {
                $finishedCount++;
                if (($item['status'] ?? 'done') === 'done') {
                    $doneCount++;
                } else {
                    $failedCount++;
                }
            } elseif (($item['status'] ?? 'pending') !== 'pending' && $activeIndex === null) {
                $activeIndex = $index;
                $active = $item;
            }
        }

        $activePercent = $active !== null && is_numeric($active['percent'] ?? null)
            ? max(0, min(100, (int) $active['percent']))
            : 0;
        $progress = max(0.0, min(1.0, ($finishedCount + ($active !== null ? $activePercent / 100 : 0.0)) / $total));
        $labelIndex = $activeIndex !== null ? $activeIndex + 1 : min($total, $finishedCount);
        $percentLabel = (int) round($progress * 100);

        $music = TelegramEmoji::tag(TelegramEmoji::MUSIC_ID, '🎵', $custom);
        $fire = TelegramEmoji::tag(TelegramEmoji::FIRE_ID, '🔥', $custom);
        $check = TelegramEmoji::tag(TelegramEmoji::CHECK_ID, '✅', $custom);

        $html = '<h2>'.$music.' <b>'.e(__('telegram.soundcloud.playlist.progress.title', ['title' => $title])).'</b></h2>';
        $html .= '<p><code>'.$this->bar($progress).'</code> <b>'.$labelIndex.'/'.$total.'</b> · '.$percentLabel.'%</p>';
        $html .= '<hr/>';

        $completed = $this->completedTracksList($tracks, $custom);
        if ($completed !== '') {
            $html .= $completed;
        }

        if ($active !== null) {
            $stateLine = $this->stateLine((string) $active['status'], $activePercent, $custom);
            $activeTitle = e((string) ($active['title'] ?? 'Track'));
            $html .= '<p>🎧 <b>'.$activeTitle.'</b><br>'.$stateLine.'</p>';
        } else {
            $pending = count($tracks) - $finishedCount;
            if ($pending > 0) {
                $html .= '<p>⏳ '.e(__('telegram.soundcloud.playlist.progress.pending', ['count' => $pending])).'</p>';
                if ($finishedCount === 0) {
                    $html .= '<p>'.$fire.' '.e(__('telegram.soundcloud.playlist.confirm.starting')).'</p>';
                }
            }
        }

        if (count($tracks) > 0 && $finishedCount >= count($tracks)) {
            $footer = $check.' '.e(__('telegram.soundcloud.playlist.progress.finished', [
                'done' => $doneCount,
                'total' => count($tracks),
            ]));
            if ($failedCount > 0) {
                $footer .= ' · '.e(__('telegram.soundcloud.playlist.progress.skipped', ['count' => $failedCount]));
            }
            $html .= '<footer>'.$footer.'</footer>';
        }

        return $html;
    }

    private function sendRich(string $html): Message|FailResult
    {
        return SpiritBox::sendRichMessage(
            richMessage: new InputRichMessage(
                html: $html,
                skipEntityDetection: true,
            ),
            replyParameters: new ReplyParameters(Extrasense::message()->messageId),
        );
    }

    /**
     * @param  array<int, mixed>  $tracks
     */
    private function completedTracksList(array $tracks, bool $custom): string
    {
        $items = [];
        foreach ($tracks as $item) {
            if (! is_array($item) || empty($item['finished'])) {
                continue;
            }
            $title = e((string) ($item['title'] ?? 'Track'));
            $url = (string) ($item['url'] ?? '');
            $titleHtml = $url !== '' ? '<a href="'.e($url).'">'.$title.'</a>' : $title;
            $status = (string) ($item['status'] ?? 'done');

            if ($status === 'done') {
                $items[] = '<li><input type="checkbox" checked> '.$titleHtml.'</li>';
            } else {
                $label = match ($status) {
                    'protected' => __('telegram.soundcloud.playlist.track.protected'),
                    'error_large' => __('telegram.soundcloud.playlist.track.error_large'),
                    'busy' => __('telegram.soundcloud.playlist.track.busy'),
                    default => __('telegram.soundcloud.playlist.track.error'),
                };
                $items[] = '<li><input type="checkbox"> '.$titleHtml.' <i>· '.e($label).'</i></li>';
            }
        }

        if ($items === []) {
            return '';
        }

        $notes = TelegramEmoji::tag(TelegramEmoji::NOTES_ID, '🎶', $custom);

        return '<h4>'.$notes.' '.e(__('telegram.soundcloud.playlist.progress.tracks')).'</h4><ul>'.implode('', $items).'</ul>';
    }

    private function stateLine(string $state, int $percent, bool $custom): string
    {
        [$emojiId, $emoji, $label] = $this->stateMeta($state);
        $line = TelegramEmoji::tag($emojiId, $emoji, $custom).' '.e($label);
        if ($state === 'download') {
            $line .= ' · '.$percent.'%';
        }

        return $line;
    }

    private function bar(float $progress): string
    {
        $filled = (int) round($progress * self::BAR_SEGMENTS);
        if ($progress > 0.0 && $filled === 0) {
            $filled = 1;
        }

        return str_repeat('▰', $filled).str_repeat('▱', self::BAR_SEGMENTS - $filled);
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
