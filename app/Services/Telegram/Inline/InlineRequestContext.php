<?php

namespace App\Services\Telegram\Inline;

use Illuminate\Support\Facades\Cache;
use Phptg\BotApi\Type\Update\Update;

class InlineRequestContext
{
    private ?float $startedAt = null;

    private ?string $userKey = null;

    private ?string $queryId = null;

    public function run(Update $update, callable $callback): mixed
    {
        $this->startedAt = microtime(true);
        $this->queryId = $update->inlineQuery->id;
        $this->userKey = 'inline:latest:'.$update->inlineQuery->from->id;
        Cache::lock($this->userKey.':registration', 2)->block(1, function () use ($update) {
            $latest = Cache::get($this->userKey);
            if (! is_array($latest) || ($latest['update_id'] ?? 0) <= $update->updateId) {
                Cache::put($this->userKey, ['update_id' => $update->updateId, 'query_id' => $this->queryId], 60);
            }
        });
        try {
            return $this->current() ? $callback() : response('', 200);
        } finally {
            $this->startedAt = null;
            $this->userKey = null;
            $this->queryId = null;
        }
    }

    public function active(): bool
    {
        return $this->startedAt !== null;
    }

    public function remaining(): float
    {
        return $this->startedAt === null ? 8 : max(0, 8 - (microtime(true) - $this->startedAt));
    }

    public function current(): bool
    {
        return $this->remaining() >= 0.5 && ($this->userKey === null || (Cache::get($this->userKey)['query_id'] ?? null) === $this->queryId);
    }

    public function sourceTimeout(int $normal): float
    {
        return $this->active() ? max(0.1, min(4, $this->remaining() - 2)) : $normal;
    }
}
