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
     * @return array<string, mixed>
     */
    public function create(string $token, string $title, array $tracks, string $type = 'playlist'): array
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
                'soundcloud_id' => is_numeric($track['soundcloud_id'] ?? null) ? (int) $track['soundcloud_id'] : 0,
                'uploader' => is_string($track['uploader'] ?? null) ? $track['uploader'] : '',
                'duration' => is_numeric($track['duration'] ?? null) ? (float) $track['duration'] : null,
                'status' => 'pending',
                'percent' => null,
                'finished' => false,
                'file_id' => null,
            ];
        }

        $run = [
            'type' => $type,
            'title' => $title,
            'total' => count($items),
            'tracks' => $items,
        ];

        $this->put($token, $run);

        return $run;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $token): ?array
    {
        $run = Cache::get(self::PREFIX.$token);

        return is_array($run) ? $run : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function ensure(
        string $token,
        string $title,
        int $total,
        int $position,
        string $trackTitle,
        string $trackUrl,
        int $soundcloudId = 0,
        string $uploader = '',
        ?float $duration = null,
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
                if ((int) ($run['tracks'][$index]['soundcloud_id'] ?? 0) === 0 && $soundcloudId > 0) {
                    $run['tracks'][$index]['soundcloud_id'] = $soundcloudId;
                }
                if (($run['tracks'][$index]['uploader'] ?? '') === '' && $uploader !== '') {
                    $run['tracks'][$index]['uploader'] = $uploader;
                }
                if (($run['tracks'][$index]['duration'] ?? null) === null && $duration !== null) {
                    $run['tracks'][$index]['duration'] = $duration;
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
                'soundcloud_id' => 0,
                'uploader' => '',
                'duration' => null,
                'status' => 'pending',
                'percent' => null,
                'finished' => false,
                'file_id' => null,
            ];
        }
        $index = min($total - 1, $index);
        $items[$index]['title'] = $trackTitle;
        $items[$index]['url'] = $trackUrl;
        $items[$index]['soundcloud_id'] = $soundcloudId;
        $items[$index]['uploader'] = $uploader;
        $items[$index]['duration'] = $duration;

        $run = [
            'type' => 'playlist',
            'title' => $title,
            'total' => $total,
            'tracks' => $items,
        ];
        $this->put($token, $run);

        return $run;
    }

    /**
     * @return array<string, mixed>|null
     */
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

    /**
     * @param  array{file_id?: string|null, title?: string, uploader?: string, duration?: float|null}  $media
     * @return array<string, mixed>|null
     */
    public function completeTrack(
        string $token,
        int $position,
        string $state = 'done',
        array $media = [],
    ): ?array {
        $run = $this->get($token);
        if ($run === null) {
            return null;
        }

        $index = max(0, $position - 1);
        if (! isset($run['tracks'][$index]) || ! is_array($run['tracks'][$index])) {
            return $run;
        }

        $track = $run['tracks'][$index];
        $track['status'] = $state;
        $track['percent'] = null;
        $track['finished'] = true;

        if (array_key_exists('file_id', $media)) {
            $fileId = $media['file_id'];
            $track['file_id'] = is_string($fileId) && $fileId !== '' ? $fileId : null;
        }
        if (is_string($media['title'] ?? null) && $media['title'] !== '') {
            $track['title'] = $media['title'];
        }
        if (is_string($media['uploader'] ?? null)) {
            $track['uploader'] = $media['uploader'];
        }
        if (is_numeric($media['duration'] ?? null)) {
            $track['duration'] = (float) $media['duration'];
        }

        $run['tracks'][$index] = $track;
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
