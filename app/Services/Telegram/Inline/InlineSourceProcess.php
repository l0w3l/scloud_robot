<?php

namespace App\Services\Telegram\Inline;

use App\Exceptions\Services\Soundcloud\BadFormatsException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\RuntimeException;

class InlineSourceProcess
{
    public function __construct(private InlineRequestContext $context) {}

    /**
     * @param  array<int, string>  $command
     * @param  array<string, string>  $environment
     */
    public function run(array $command, int $normalTimeout = 120, array $environment = [])
    {
        if (! $this->context->active()) {
            $pending = Process::timeout($normalTimeout);
            if ($environment !== []) {
                $pending->env($environment);
            }

            return $pending->run($command);
        }
        $timeout = max(1, (int) ceil($this->context->sourceTimeout($normalTimeout)));
        $started = microtime(true);
        $pending = Process::timeout($timeout);
        if ($environment !== []) {
            $pending->env($environment);
        }
        $process = $pending->start($command);
        try {
            while (true) {
                if (! $this->context->current()) {
                    throw new SupersededInlineRequest;
                }
                if (! $process->running()) {
                    return $process->wait();
                }
                if (microtime(true) - $started >= $timeout) {
                    throw new BadFormatsException('Inline source exceeded its time budget');
                }
                usleep(50_000);
            }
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
