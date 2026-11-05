<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

class UpdateYtDlp extends Command
{
    protected $signature = 'ytdlp:update';

    protected $description = 'Install the latest stable yt-dlp atomically in storage';

    public function handle(): int
    {
        $lock = Cache::lock('ytdlp:update', 300);
        if (! $lock->get()) {
            $this->warn('Update already running.');

            return self::SUCCESS;
        }
        $temporary = storage_path('app/bin/yt-dlp.new');
        try {
            File::ensureDirectoryExists(dirname($temporary));
            $release = Http::timeout(30)->get('https://api.github.com/repos/yt-dlp/yt-dlp/releases/latest')->throw()->json('tag_name');
            if (! is_string($release) || ! preg_match('/^[0-9.]+$/', $release)) {
                throw new \RuntimeException('Invalid release tag');
            }
            $base = "https://github.com/yt-dlp/yt-dlp/releases/download/{$release}/";
            $binary = Http::timeout(120)->get($base.'yt-dlp')->throw()->body();
            $checksums = Http::timeout(30)->get($base.'SHA2-256SUMS')->throw()->body();
            if (! preg_match('/^([a-f0-9]{64})\s+\*?yt-dlp$/m', $checksums, $match) || ! hash_equals($match[1], hash('sha256', $binary))) {
                throw new \RuntimeException('yt-dlp checksum mismatch');
            }
            File::put($temporary, $binary);
            chmod($temporary, 0755);
            Process::timeout(30)->run([$temporary, '--version'])->throw();
            if (! rename($temporary, storage_path('app/bin/yt-dlp'))) {
                throw new \RuntimeException('Unable to activate yt-dlp');
            }
            $this->info("yt-dlp {$release} installed.");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            File::delete($temporary);
            $lock->release();
        }
    }
}
