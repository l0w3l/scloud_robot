<?php

declare(strict_types=1);

namespace App\Services\YtDlp;

use Illuminate\Support\Facades\Log;

class YtDlpBinary
{
    public static function managedDirectory(): string
    {
        $configured = config('ytdlp.managed_dir');

        return is_string($configured) && trim($configured) !== ''
            ? rtrim($configured, '/')
            : storage_path('app/bin');
    }

    public static function managedPath(): string
    {
        return self::managedDirectory().'/yt-dlp';
    }

    public static function statusPath(): string
    {
        return self::managedDirectory().'/yt-dlp.json';
    }

    public static function previousPath(): string
    {
        return self::managedDirectory().'/yt-dlp.previous';
    }

    public static function path(): string
    {
        $managed = self::managedPath();

        if (self::isTrustedExecutable($managed)) {
            return $managed;
        }

        if (file_exists($managed) || is_link($managed)) {
            Log::warning('Ignoring untrusted managed yt-dlp binary', ['path' => $managed]);
        }

        $configured = config('ytdlp.binary', 'yt-dlp');

        return is_string($configured) && $configured !== '' ? $configured : 'yt-dlp';
    }

    public static function isTrustedExecutable(string $path): bool
    {
        if (is_link($path) || ! is_file($path) || ! is_executable($path)) {
            return false;
        }

        $permissions = @fileperms($path);

        // Group/world writable managed binaries are never trusted.
        return $permissions !== false && ($permissions & 0o022) === 0;
    }
}
