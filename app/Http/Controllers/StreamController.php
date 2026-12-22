<?php

namespace App\Http\Controllers;

use App\Exceptions\Services\Soundcloud\ProtectedMediaException;
use App\Services\FFMpeg\FFMpegService;
use App\Services\FFMpeg\FFMpegServiceInterface;
use App\Services\Media\SoundcloudCoverService;
use App\Services\YtDlp\Soundcloud\SoundcloudService;
use App\Services\YtDlp\YtDlpServiceFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class StreamController extends Controller
{
    public function stream(string $hash, FFMpegServiceInterface $fFMpegService, YtDlpServiceFactory $ytDlpServiceFactory)
    {
        $url = base64_decode(preg_replace('/\.mp3$/', '', $hash), true);
        abort_unless(is_string($url) && preg_match('~^https://soundcloud\.com/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+$~D', $url), 404);

        try {
            $file = FFMpegService::fragmentPath($url);
            if (! is_file($file) || filesize($file) === 0) {
                $key = 'stream:'.md5($url);
                // Resolve once across simultaneous HEAD/GET requests.
                $streamUrl = Cache::lock('resolve:'.md5($url), 35)->block(25, fn () => $ytDlpServiceFactory->soundcloud()->streamUrl($url));
                $coverPath = null;
                try {
                    $coverUrl = app(SoundcloudService::class)->coverUrl($url);
                    $coverPath = app(SoundcloudCoverService::class)->prepare($coverUrl);
                    $file = $fFMpegService->getFragmentPath($url, $streamUrl, 30, $coverPath);
                } catch (\Throwable $e) {
                    Cache::forget($key); // A signed CDN URL may have expired.
                    throw $e;
                } finally {
                    if ($coverPath !== null && is_file($coverPath)) {
                        @unlink($coverPath);
                    }
                }
            }

            // BinaryFileResponse handles HEAD, Content-Length and byte ranges.
            return response()->file($file, [
                'Content-Type' => 'audio/mpeg',
                'Content-Disposition' => 'inline; filename="preview.mp3"',
                'Cache-Control' => 'public, max-age=3600',
                'Access-Control-Allow-Origin' => '*',
            ]);
        } catch (ProtectedMediaException $e) {
            Log::notice('Audio preview skipped: protected track', ['url' => $url, 'error' => $e->getMessage()]);

            return response('', 404)->header('Cache-Control', 'no-store');
        } catch (\Throwable $e) {
            Log::warning('Audio preview failed', ['url' => $url, 'error' => $e->getMessage()]);

            return response('', 503)->header('Retry-After', '5')->header('Cache-Control', 'no-store');
        }
    }
}
