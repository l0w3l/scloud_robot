<?php

declare(strict_types=1);

namespace App\Services\YtDlp;

use App\Services\Telegram\Inline\InlineSourceProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class YtDlpClient
{
    /**
     * Build a yt-dlp command with shared production tuning and cleanup hooks.
     *
     * @param  array<int, string>  $arguments
     */
    public function prepare(array $arguments, bool $withCookies = true): YtDlpCommand
    {
        $temporaryCookies = $withCookies ? $this->copyCookies() : null;
        $command = [
            YtDlpBinary::path(),
            ...$this->baseArguments($temporaryCookies),
            ...$arguments,
        ];

        return new YtDlpCommand($command, $temporaryCookies);
    }

    /**
     * @param  array<int, string>  $arguments
     */
    public function run(array $arguments, int $timeout = 120, bool $inlineAware = false): ProcessResult
    {
        $prepared = $this->prepare($arguments);

        try {
            if ($inlineAware) {
                return app(InlineSourceProcess::class)->run($prepared->command, $timeout, $this->environment());
            }

            return Process::timeout($timeout)->env($this->environment())->run($prepared->command);
        } finally {
            $prepared->cleanup();
        }
    }

    /**
     * Run yt-dlp and stream stdout/stderr chunks to a callback.
     *
     * @param  array<int, string>  $arguments
     * @param  callable(string, string): void  $onOutput
     */
    public function stream(array $arguments, callable $onOutput, int $timeout = 600): ProcessResult
    {
        $prepared = $this->prepare($arguments);

        try {
            return Process::timeout($timeout)
                ->env($this->environment())
                ->start($prepared->command)
                ->wait(static function (string $type, string $output) use ($onOutput): void {
                    $onOutput($type, $output);
                });
        } finally {
            $prepared->cleanup();
        }
    }

    public function cacheDirectory(): string
    {
        $configured = config('ytdlp.cache_dir');

        return is_string($configured) && trim($configured) !== ''
            ? rtrim($configured, '/')
            : storage_path('app/yt-dlp-cache');
    }

    /**
     * @return array<string, string>
     */
    public function environment(): array
    {
        $cache = $this->cacheDirectory();

        return [
            'DENO_DIR' => $cache.'/deno',
            'XDG_CACHE_HOME' => $cache,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function baseArguments(?string $temporaryCookies = null): array
    {
        $cache = $this->cacheDirectory();
        File::ensureDirectoryExists($cache);
        File::ensureDirectoryExists($cache.'/deno');
        File::ensureDirectoryExists(storage_path('app/tmp'));

        $arguments = [
            '--ignore-config',
            '--cache-dir', $cache,
            '--color', 'never',
            '--socket-timeout', (string) max(1, (int) config('ytdlp.socket_timeout', 20)),
            '--retries', (string) max(0, (int) config('ytdlp.retries', 5)),
            '--fragment-retries', (string) max(0, (int) config('ytdlp.fragment_retries', 5)),
            '--extractor-retries', (string) max(0, (int) config('ytdlp.extractor_retries', 2)),
            '--file-access-retries', (string) max(0, (int) config('ytdlp.file_access_retries', 3)),
            '--concurrent-fragments', (string) max(1, (int) config('ytdlp.concurrent_fragments', 4)),
        ];

        foreach ((array) config('ytdlp.retry_sleep', []) as $retrySleep) {
            if (is_string($retrySleep) && preg_match('/^[a-z_]+:/i', $retrySleep)) {
                $arguments[] = '--retry-sleep';
                $arguments[] = $retrySleep;
            }
        }

        $this->appendOption($arguments, '--proxy', config('ytdlp.proxy'));
        $this->appendOption($arguments, '--impersonate', config('ytdlp.impersonate'));
        $this->appendOption($arguments, '--xff', config('ytdlp.xff'));
        $this->appendOption($arguments, '--js-runtimes', config('ytdlp.js_runtimes'));
        $this->appendOption($arguments, '--ffmpeg-location', config('ytdlp.ffmpeg_location'));
        $this->appendOption($arguments, '--cookies', $temporaryCookies);

        $remoteComponents = config('ytdlp.remote_components');
        if ($remoteComponents === 'none' || $remoteComponents === false) {
            $arguments[] = '--no-remote-components';
        } elseif (is_string($remoteComponents) && trim($remoteComponents) !== '') {
            $arguments[] = '--remote-components';
            $arguments[] = trim($remoteComponents);
        }

        $extractorArgs = array_values(array_filter((array) config('ytdlp.extractor_args', []), 'is_string'));
        $hasGenericImpersonate = collect($extractorArgs)->contains(fn (string $arg): bool => str_starts_with($arg, 'generic:'));
        $genericImpersonate = config('ytdlp.generic_impersonate');
        if (! $hasGenericImpersonate && is_string($genericImpersonate) && trim($genericImpersonate) !== '') {
            $extractorArgs[] = 'generic:impersonate='.trim($genericImpersonate);
        }
        $hasPotProvider = collect($extractorArgs)->contains(fn (string $arg): bool => str_starts_with($arg, 'youtubepot-'));
        $potProviderUrl = config('ytdlp.pot_provider_url');
        if (! $hasPotProvider && is_string($potProviderUrl) && trim($potProviderUrl) !== '') {
            $extractorArgs[] = 'youtubepot-bgutilhttp:base_url='.trim($potProviderUrl);
        }
        foreach ($extractorArgs as $extractorArg) {
            $arguments[] = '--extractor-args';
            $arguments[] = $extractorArg;
        }

        $this->appendOption($arguments, '--sleep-requests', config('ytdlp.sleep_requests'));
        $sleepInterval = config('ytdlp.sleep_interval');
        $this->appendOption($arguments, '--sleep-interval', $sleepInterval);
        if ($sleepInterval !== null && trim((string) $sleepInterval) !== '') {
            $this->appendOption($arguments, '--max-sleep-interval', config('ytdlp.max_sleep_interval'));
        }

        return $arguments;
    }

    /**
     * Path to the shared Netscape cookie file.
     *
     * Without an explicit YTDLP_COOKIES_FILE the managed refresher output
     * (storage/app/cookies.txt) is picked up automatically when present.
     */
    public function cookieFilePath(): string
    {
        $configured = config('ytdlp.cookies_file');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return storage_path('app/cookies.txt');
    }

    private function copyCookies(): ?string
    {
        $configured = config('ytdlp.cookies_file');
        $source = $this->cookieFilePath();

        if ($configured !== null && (! is_string($configured) || trim($configured) === '')) {
            return null;
        }

        if ($configured === null) {
            // Auto-detected default path: absence is normal until the refresher signs in.
            if (! is_file($source) || ! is_readable($source)) {
                return null;
            }
        } elseif (! is_file($source) || ! is_readable($source)) {
            Log::warning('yt-dlp cookies file is not readable', ['path' => $source]);

            return null;
        }

        $directory = storage_path('app/tmp');
        File::ensureDirectoryExists($directory);
        $target = $directory.'/yt-dlp-cookies-'.getmypid().'-'.Str::lower(Str::random(8)).'.txt';
        if (! @copy($source, $target)) {
            Log::warning('Unable to copy yt-dlp cookies file', ['path' => $source]);

            return null;
        }

        @chmod($target, 0600);

        return $target;
    }

    /**
     * @param  array<int, string>  $arguments
     */
    private function appendOption(array &$arguments, string $option, mixed $value): void
    {
        if ($value === null) {
            return;
        }
        if (is_string($value) && trim($value) === '') {
            return;
        }

        $arguments[] = $option;
        $arguments[] = is_scalar($value) ? (string) $value : '';
    }
}
