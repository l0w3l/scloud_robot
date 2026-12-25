<?php

namespace App\Console\Commands;

use App\Services\YtDlp\YtDlpBinary;
use App\Services\YtDlp\YtDlpClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class StatusYtDlp extends Command
{
    protected $signature = 'ytdlp:status {--json : Print a machine-readable status}';

    protected $description = 'Show the active yt-dlp binary, version and updater metadata';

    public function handle(): int
    {
        $managed = YtDlpBinary::managedPath();
        $active = YtDlpBinary::path();
        $managedTrusted = YtDlpBinary::isTrustedExecutable($managed);
        $version = $this->version($active);
        $statusPath = YtDlpBinary::statusPath();
        $status = is_file($statusPath) ? json_decode((string) @file_get_contents($statusPath), true) : null;

        $cookies = $this->cookieStatus();

        $payload = [
            'active_binary' => $active,
            'active_version' => $version,
            'managed_binary' => $managed,
            'managed_trusted' => $managedTrusted,
            'managed_version' => $managedTrusted ? $this->version($managed) : null,
            'status' => is_array($status) ? $status : null,
            'cookies' => $cookies,
            'ffmpeg' => $this->version(['ffmpeg', '-version'], firstLine: true),
            'ffprobe' => $this->version(['ffprobe', '-version'], firstLine: true),
            'deno' => $this->version(['deno', '--version'], firstLine: true),
        ];

        if ($this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $version !== null ? self::SUCCESS : self::FAILURE;
        }

        $this->line('Active binary: '.$payload['active_binary']);
        $this->line('Active version: '.($payload['active_version'] ?? 'unavailable'));
        $this->line('Managed binary: '.$payload['managed_binary'].' ('.($managedTrusted ? 'trusted' : 'absent/untrusted').')');
        $this->line('FFmpeg: '.($payload['ffmpeg'] ?? 'unavailable'));
        $this->line('Deno: '.($payload['deno'] ?? 'unavailable'));
        if (is_array($status)) {
            $this->line('Last update: '.($status['installed_at'] ?? 'unknown').' ('.($status['release'] ?? 'unknown').')');
        }
        $this->line(
            'Cookies: '.$cookies['file']
            .' ('.($cookies['exists'] ? 'present' : 'missing')
            .($cookies['exists'] ? ', authenticated: '.($cookies['authenticated'] ? 'yes' : 'no') : '')
            .')'
        );
        if (is_array($cookies['refresher'])) {
            $this->line(
                'YouTube cookie refresher: '
                .($cookies['refresher']['state'] ?? 'unknown')
                .' (last success: '.($cookies['refresher']['last_success_at'] ?? 'never').')'
            );
        }

        return $version !== null ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, mixed>
     */
    private function cookieStatus(): array
    {
        $path = app(YtDlpClient::class)->cookieFilePath();
        $exists = is_file($path);
        $modifiedAt = $exists ? @filemtime($path) : false;
        $authenticated = false;

        if ($exists && is_readable($path)) {
            $handle = @fopen($path, 'r');
            if ($handle !== false) {
                while (($line = fgets($handle)) !== false) {
                    $line = rtrim($line, "\r\n");
                    if ($line === '' || ($line[0] === '#' && ! str_starts_with($line, '#HttpOnly_'))) {
                        continue;
                    }
                    $fields = explode("\t", $line);
                    if (count($fields) < 7) {
                        continue;
                    }
                    $name = $fields[5];
                    $value = $fields[6];
                    $expires = (int) $fields[4];
                    if (in_array($name, ['SID', 'HSID', 'SSID', 'APISID', 'SAPISID', '__Secure-1PSID', '__Secure-3PSID'], true)
                        && $value !== ''
                        && ($expires === 0 || $expires > time())) {
                        $authenticated = true;
                        break;
                    }
                }
                fclose($handle);
            }
        }

        $statusPath = dirname($path).'/youtube-cookies-status.json';
        $refresher = is_file($statusPath)
            ? json_decode((string) @file_get_contents($statusPath), true)
            : null;

        return [
            'file' => $path,
            'exists' => $exists,
            'modified_at' => is_int($modifiedAt) ? date(DATE_ATOM, $modifiedAt) : null,
            'age_seconds' => is_int($modifiedAt) ? max(0, time() - $modifiedAt) : null,
            'authenticated' => $authenticated,
            'refresher' => is_array($refresher) ? $refresher : null,
        ];
    }

    /**
     * @param  string|array<int, string>  $target
     */
    private function version(string|array $target, bool $firstLine = false): ?string
    {
        $command = is_array($target) ? $target : [$target, '--version'];

        try {
            $result = Process::timeout(10)->run($command);
        } catch (\Throwable) {
            return null;
        }

        if ($result->failed()) {
            return null;
        }

        $output = trim($result->output() !== '' ? $result->output() : $result->errorOutput());
        if ($output === '') {
            return null;
        }

        return $firstLine ? explode("\n", $output, 2)[0] : $output;
    }
}
