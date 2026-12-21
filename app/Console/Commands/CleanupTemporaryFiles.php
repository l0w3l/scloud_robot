<?php

namespace App\Console\Commands;

use App\Services\YtDlp\YtDlpBinary;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class CleanupTemporaryFiles extends Command
{
    protected $signature = 'media:cleanup {--hours= : Override the maximum age in hours}';

    protected $description = 'Remove stale temporary downloads and previews without touching active jobs';

    public function handle(): int
    {
        $hours = max(1, (int) ($this->option('hours') ?: config('ytdlp.temp_ttl_hours', 24)));
        $cutoff = now()->subHours($hours)->getTimestamp();
        $removed = 0;

        $temporaryRoots = [
            storage_path('app/tmp'),
            storage_path('app/generic'),
            storage_path('app/tiktok'),
            storage_path('app/public/youtube'),
            storage_path('app/public/soundcloud'),
            storage_path('app/hls'),
        ];

        foreach ($temporaryRoots as $root) {
            File::ensureDirectoryExists($root);
            foreach (File::directories($root) as $directory) {
                if ($this->newestMtime($directory) < $cutoff) {
                    File::deleteDirectory($directory);
                    $removed++;
                }
            }
            foreach (File::files($root) as $file) {
                if ($file->getMTime() < $cutoff) {
                    File::delete($file->getPathname());
                    $removed++;
                }
            }
        }

        // Abandoned updater temporary files are never needed after an hour.
        $binDirectory = YtDlpBinary::managedDirectory();
        if (is_dir($binDirectory)) {
            foreach (File::files($binDirectory) as $file) {
                if (str_ends_with($file->getFilename(), '.new') && $file->getMTime() < now()->subHour()->getTimestamp()) {
                    File::delete($file->getPathname());
                    $removed++;
                }
            }
        }

        $this->info("Removed {$removed} stale temporary entries.");

        return self::SUCCESS;
    }

    private function newestMtime(string $directory): int
    {
        $newest = @filemtime($directory) ?: 0;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($iterator as $item) {
                if ($item->isFile() || $item->isLink()) {
                    $newest = max($newest, $item->getMTime());
                }
            }
        } catch (\Throwable) {
            return time();
        }

        return $newest;
    }
}
