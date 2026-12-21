<?php

namespace App\Console\Commands;

use App\Services\YtDlp\YtDlpBinary;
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

        $payload = [
            'active_binary' => $active,
            'active_version' => $version,
            'managed_binary' => $managed,
            'managed_trusted' => $managedTrusted,
            'managed_version' => $managedTrusted ? $this->version($managed) : null,
            'status' => is_array($status) ? $status : null,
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

        return $version !== null ? self::SUCCESS : self::FAILURE;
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
