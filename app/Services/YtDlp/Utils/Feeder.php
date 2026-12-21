<?php

declare(strict_types=1);

namespace App\Services\YtDlp\Utils;

use App\Data\YtDlp\EventData;

final class Feeder
{
    /** @var array<string, string> */
    private array $buffers = [];

    public function __construct(
        private readonly OutputParser $parser,
    ) {}

    /**
     * @return array<EventData>
     */
    public function feed(string $chunk, string $stream): array
    {
        $key = in_array($stream, ['err', 'stderr'], true) ? 'stderr' : 'stdout';
        // нормализуем переносы, потому что yt-dlp может писать \r\n или просто \n
        $this->buffers[$key] = ($this->buffers[$key] ?? '').str_replace("\r\n", "\n", $chunk);

        $events = [];

        while (($pos = strpos($this->buffers[$key], "\n")) !== false) {
            $line = substr($this->buffers[$key], 0, $pos);
            $this->buffers[$key] = substr($this->buffers[$key], $pos + 1);

            $evt = $this->parser->parseLine($line, $key);
            if ($evt) {
                $events[] = $evt;
            }
        }

        return $events;
    }

    public function flush(string $stream = 'stdout'): ?EventData
    {
        $key = in_array($stream, ['err', 'stderr'], true) ? 'stderr' : 'stdout';
        $tail = trim($this->buffers[$key] ?? '');
        $this->buffers[$key] = '';

        return $tail !== '' ? $this->parser->parseLine($tail, $key) : null;
    }
}
