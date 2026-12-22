<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Cache;

class SoundcloudPlaylistRunStore
{
    private const PREFIX = 'soundcloud:playlist:run:';

    private const TTL_HOURS = 12;

    /**
     * @param  array<int, mixed>  $tracks
     * @return array{title: string, total: int, tracks: array<int, array<string, mixed>>}
     */
    public function create(string $token, string $title, array $tracks): array
    {
        $items = [];
        foreach ($tracks as $track) {
            if (! is_array($track)) {
                continue;
            }
            $url = (string) ($track['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $items[] = [
                'title' => (string) ($track['title'] ?? 'Track'),
                'url' => $url,
                'status' => 'pending',
                'percent' => null,
                'finished' => false,
            ];
        }

        $run = [
            'title' => $title,
            'total' => count($items),
            'tracks' => $items,
        ];

        $this->put($token, $run);

        return $run;
    }

    public function get(string $token): ?array
    {
        $run = Cache::get(self::PREFIX.$token);

        return is_array($run) ? $run : null;
    }

    public function ensure(
        string $token,
        string $title,
        int $total,
        int $position,
        string $trackTitle,
        string $trackUrl,
    ): array {
        $run = $this->get($token);
        $index = max(0, $position - 1);

        if ($run !== null) {
            if (isset($run['tracks'][$index]) && is_array($run['tracks'][$index])) {
                if (($run['tracks'][$index]['title'] ?? '') === '') {
                    $run['tracks'][$index]['title'] = $trackTitle;
                }
                if (($run['tracks'][$index]['url'] ?? '') === '') {
                    $run['tracks'][$index]['url'] = $trackUrl;
                }
                $this->put($token, $run);
            }

            return $run;
        }

        $total = max($total, $position, 1);
        $items = [];
        for ($i = 0; $i < $total; $i++) {
            $items[] = [
                'title' => '',
                'url' => '',
                'status' => 'pending',
                'percent' => null,
                'finished' => false,
            ];
        }
        $index = min($total - 1, $index);
        $items[$index]['title'] = $trackTitle;
        $items[$index]['url'] = $trackUrl;

        $run = [
            'title' => $title,
            'total' => $total,
            'tracks' => $items,
        ];
        $this->put($token, $run);

        return $run;
    }

    public function updateTrack(
        string $token,
        int $position,
        string $state,
        ?int $percent,
        bool $finished,
    ): ?array {
        $run = $this->get($token);
        if ($run === null) {
            return null;
        }

        $index = max(0, $position - 1);
        if (! isset($run['tracks'][$index]) || ! is_array($run['tracks'][$index])) {
            return $run;
        }

        $run['tracks'][$index]['status'] = $state;
        $run['tracks'][$index]['percent'] = $percent;
        $run['tracks'][$index]['finished'] = $finished;
        $this->put($token, $run);

        return $run;
    }

    public function forget(string $token): void
    {
        Cache::forget(self::PREFIX.$token);
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function put(string $token, array $run): void
    {
        Cache::put(self::PREFIX.$token, $run, now()->addHours(self::TTL_HOURS));
    }
}
