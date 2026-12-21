<?php

namespace App\Console\Commands;

use App\Services\YtDlp\YtDlpBinary;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class UpdateYtDlp extends Command
{
    protected $signature = 'ytdlp:update
        {--check : Check the latest release without installing it}
        {--force : Install even when the managed binary is already up to date}';

    protected $description = 'Install the latest yt-dlp release atomically in the managed directory';

    public function handle(): int
    {
        $directory = YtDlpBinary::managedDirectory();
        File::ensureDirectoryExists($directory);

        $lockPath = $directory.'/.update.lock';
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false) {
            $this->error("Unable to open update lock: {$lockPath}");

            return self::FAILURE;
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->warn('Update already running.');

            return self::SUCCESS;
        }

        $temporary = null;

        try {
            $release = $this->latestRelease();
            $current = $this->managedVersion();

            if ($this->option('check')) {
                $this->line('Installed: '.($current ?? 'none'));
                $this->line('Latest: '.$release);

                return self::SUCCESS;
            }

            if (! $this->option('force') && $current === $release) {
                $this->info("yt-dlp {$release} is already installed.");
                $this->writeStatus($release, $this->readStatus()['checksum'] ?? null, $current);

                return self::SUCCESS;
            }

            $base = sprintf(
                'https://github.com/%s/releases/download/%s/',
                trim((string) config('ytdlp.update_repository', 'yt-dlp/yt-dlp'), '/'),
                $release
            );

            $binary = $this->download($base.'yt-dlp', 120);
            $maxBytes = (int) config('ytdlp.update_max_bytes', 30_000_000);
            if ($binary === '' || strlen($binary) > $maxBytes) {
                throw new \RuntimeException('yt-dlp download is empty or exceeds the size limit');
            }

            $checksums = $this->download($base.'SHA2-256SUMS', 30);
            if (! preg_match('/^([a-f0-9]{64})\s+\*?yt-dlp$/m', $checksums, $match)) {
                throw new \RuntimeException('yt-dlp checksum entry not found');
            }
            $checksum = hash('sha256', $binary);
            if (! hash_equals($match[1], $checksum)) {
                throw new \RuntimeException('yt-dlp checksum mismatch');
            }

            $temporary = $directory.'/yt-dlp.'.getmypid().'.'.bin2hex(random_bytes(6)).'.new';
            $written = File::put($temporary, $binary);
            if ($written !== strlen($binary)) {
                throw new \RuntimeException('Unable to write the downloaded yt-dlp binary');
            }
            if (! @chmod($temporary, 0750)) {
                throw new \RuntimeException('Unable to make yt-dlp executable');
            }

            $validation = Process::timeout(30)->run([$temporary, '--version'])->throw();
            $version = trim($validation->output());
            if ($version === '' || ($version !== $release && ! str_starts_with($release, $version.'.'))) {
                throw new \RuntimeException("Unexpected yt-dlp version: {$version}");
            }
            $impersonation = Process::timeout(20)->run([$temporary, '--list-impersonate-targets']);
            if ($impersonation->successful() && ! str_contains(strtolower($impersonation->output()), 'curl_cffi')) {
                Log::warning('yt-dlp has no curl_cffi impersonation targets; install curl-cffi in the runtime Python environment');
            }

            $managed = YtDlpBinary::managedPath();
            if (YtDlpBinary::isTrustedExecutable($managed)) {
                @copy($managed, YtDlpBinary::previousPath());
                @chmod(YtDlpBinary::previousPath(), 0750);
            }

            if (! @rename($temporary, $managed)) {
                throw new \RuntimeException('Unable to activate yt-dlp');
            }
            $temporary = null;
            @chmod($managed, 0750);
            $directoryPermissions = @fileperms($directory);
            if ($directoryPermissions !== false && ($directoryPermissions & 0o027) !== 0) {
                @chmod($directory, 0750);
            }
            @chmod($lockPath, 0640);

            $this->writeStatus($release, $checksum, $version, $current);
            Log::info('yt-dlp updated', ['version' => $version, 'release' => $release, 'checksum' => $checksum]);
            $this->info("yt-dlp {$release} installed.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if (is_string($temporary)) {
                File::delete($temporary);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function latestRelease(): string
    {
        $repository = trim((string) config('ytdlp.update_repository', 'yt-dlp/yt-dlp'), '/');
        $response = $this->githubRequest("https://api.github.com/repos/{$repository}/releases/latest", 30);
        $release = $response->throw()->json('tag_name');

        if (! is_string($release) || ! preg_match('/^[0-9][0-9A-Za-z._-]{0,63}$/', $release)) {
            throw new \RuntimeException('Invalid release tag');
        }

        return $release;
    }

    private function download(string $url, int $timeout): string
    {
        $response = Http::timeout($timeout)
            ->connectTimeout(10)
            ->withHeaders(['User-Agent' => 'scdl-ebot/ytdlp-updater'])
            ->get($url)
            ->throw();

        if ($response->body() === '' && $response->status() !== 204) {
            throw new \RuntimeException("Empty response from {$url}");
        }

        return $response->body();
    }

    private function githubRequest(string $url, int $timeout): Response
    {
        $headers = [
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'scdl-ebot/ytdlp-updater',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
        $token = config('ytdlp.github_token');
        if (is_string($token) && trim($token) !== '') {
            $headers['Authorization'] = 'Bearer '.trim($token);
        }

        return Http::timeout($timeout)
            ->connectTimeout(10)
            ->withHeaders($headers)
            ->get($url);
    }

    private function managedVersion(): ?string
    {
        $managed = YtDlpBinary::managedPath();
        if (! YtDlpBinary::isTrustedExecutable($managed)) {
            return null;
        }

        $result = Process::timeout(15)->run([$managed, '--version']);
        if ($result->failed()) {
            return null;
        }

        $version = trim($result->output());

        return $version !== '' ? $version : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function readStatus(): array
    {
        $path = YtDlpBinary::statusPath();
        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function writeStatus(string $release, ?string $checksum, ?string $version, ?string $previousVersion = null): void
    {
        $previous = $this->readStatus();
        $previousVersionValue = $previousVersion;
        if ($previousVersionValue === null && isset($previous['version']) && is_string($previous['version'])) {
            $previousVersionValue = $previous['version'] !== $version
                ? $previous['version']
                : (is_string($previous['previous_version'] ?? null) ? $previous['previous_version'] : null);
        }
        $payload = [
            'version' => $version,
            'release' => $release,
            'repository' => config('ytdlp.update_repository', 'yt-dlp/yt-dlp'),
            'checksum' => $checksum ?? ($previous['checksum'] ?? null),
            'previous_version' => $previousVersionValue,
            'installed_at' => ($previous['version'] ?? null) === $version && isset($previous['installed_at'])
                ? $previous['installed_at']
                : now()->toIso8601String(),
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $statusPath = YtDlpBinary::statusPath();
        $temporary = $statusPath.'.'.getmypid().'.'.bin2hex(random_bytes(4)).'.tmp';
        if ($json === false || @file_put_contents($temporary, $json."\n") === false) {
            @unlink($temporary);
            Log::warning('Unable to write yt-dlp status file');
        } elseif (! @rename($temporary, $statusPath)) {
            @unlink($temporary);
            Log::warning('Unable to publish yt-dlp status file');
        } else {
            @chmod($statusPath, 0640);
        }
    }
}
