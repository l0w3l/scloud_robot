<?php

namespace App\Services\Telegram\Inline;

use App\Exceptions\Services\Soundcloud\BadFormatsException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\RuntimeException;

class InlineSourceProcess
{
    public function __construct(private InlineRequestContext $context) {}

    public function run(array $command, int $normalTimeout = 120)
    {
        if (! $this->context->active()) {
            return Process::timeout($normalTimeout)->run($command);
        }
        if (! $this->context->current()) {
            throw new SupersededInlineRequest;
        }
        $timeout = $this->context->sourceTimeout($normalTimeout);
        $started = microtime(true);
        $process = Process::timeout($timeout)->start($command);
        try {
            while ($process->running()) {
                if (! $this->context->current()) {
                    throw new SupersededInlineRequest;
                }
                if (microtime(true) - $started >= $timeout) {
                    throw new BadFormatsException('Inline source exceeded its time budget');
                }
                usleep(50_000);
            }

            return $process->wait();
        } finally {
            if ($process->running()) {
                try {
                    $process->signal(9);
                } catch (RuntimeException) {
                    // It may have exited between the status check and the signal.
                }
            }
        }
    }
}
