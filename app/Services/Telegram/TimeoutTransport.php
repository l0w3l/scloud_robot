<?php

namespace App\Services\Telegram;

use CURLFile;
use CURLStringFile;
use Phptg\BotApi\Curl\CurlException;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\DownloadFileException;
use Phptg\BotApi\Transport\MimeTypeResolver\ApacheMimeTypeResolver;
use Phptg\BotApi\Transport\MimeTypeResolver\MimeTypeResolverInterface;
use Phptg\BotApi\Transport\TransportInterface;
use Phptg\BotApi\Type\InputFile;
use RuntimeException;

class TimeoutTransport implements TransportInterface
{
    public function __construct(
        private readonly float $connectTimeout = 5.0,
        private readonly float $requestTimeout = 30.0,
        private readonly ?float $uploadTimeout = 180.0,
        private readonly MimeTypeResolverInterface $mimeTypeResolver = new ApacheMimeTypeResolver,
    ) {}

    public function get(string $url): ApiResponse
    {
        return $this->send([
            CURLOPT_HTTPGET => true,
            CURLOPT_URL => $url,
        ], $this->requestTimeout);
    }

    public function longPoll(string $url, int $timeout): ApiResponse
    {
        return $this->send([
            CURLOPT_HTTPGET => true,
            CURLOPT_URL => $url,
        ], max($this->requestTimeout, $timeout + 10));
    }

    public function post(string $url, string $body, array $headers): ApiResponse
    {
        $header = [];
        foreach ($headers as $name => $value) {
            $header[] = $name.': '.$value;
        }

        return $this->send([
            CURLOPT_POST => true,
            CURLOPT_URL => $url,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $header,
        ], $this->requestTimeout);
    }

    public function postWithFiles(string $url, array $data, array $files): ApiResponse
    {
        foreach ($files as $key => $file) {
            $data[$key] = $this->toCurlFile($file);
        }

        return $this->send([
            CURLOPT_POST => true,
            CURLOPT_URL => $url,
            CURLOPT_POSTFIELDS => $data,
        ], $this->uploadTimeout ?? $this->requestTimeout);
    }

    public function downloadFile(string $url): mixed
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new DownloadFileException('Unable to open temporary stream');
        }

        $ch = curl_init();
        if ($ch === false) {
            fclose($stream);
            throw new DownloadFileException('Unable to initialize curl');
        }

        try {
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_FILE => $stream,
                CURLOPT_FAILONERROR => true,
                ...$this->timeoutOptions($this->requestTimeout),
            ]);
            if (curl_exec($ch) === false) {
                throw new DownloadFileException('Telegram file download failed: '.curl_error($ch));
            }
            rewind($stream);

            return $stream;
        } finally {
            curl_close($ch);
        }
    }

    /**
     * @param  array<int, mixed>  $options
     */
    private function send(array $options, float $timeout): ApiResponse
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new CurlException('Unable to initialize curl');
        }

        try {
            $options += $this->timeoutOptions($timeout);
            $options[CURLOPT_RETURNTRANSFER] = true;
            curl_setopt_array($ch, $options);
            $body = curl_exec($ch);
            if ($body === false) {
                throw new CurlException('Telegram request failed: '.curl_error($ch));
            }
            $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            return new ApiResponse((int) $statusCode, (string) $body);
        } finally {
            curl_close($ch);
        }
    }

    /**
     * @return array<int, int>
     */
    private function timeoutOptions(float $timeout): array
    {
        return [
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) round($this->connectTimeout * 1000)),
            CURLOPT_TIMEOUT_MS => max(1, (int) round($timeout * 1000)),
            CURLOPT_NOSIGNAL => 1,
        ];
    }

    private function toCurlFile(InputFile $file): CURLFile|CURLStringFile
    {
        $mimeType = $this->mimeTypeResolver->resolve($file);

        if (is_string($file->pathOrResource)) {
            return new CURLFile($file->pathOrResource, $mimeType, $file->filename());
        }

        $metadata = stream_get_meta_data($file->pathOrResource);
        if (isset($metadata['uri']) && ! str_contains($metadata['uri'], '://')) {
            return new CURLFile($metadata['uri'], $mimeType, $file->filename());
        }

        if ($metadata['seekable']) {
            rewind($file->pathOrResource);
        }

        $contents = stream_get_contents($file->pathOrResource);
        if ($contents === false) {
            throw new RuntimeException('Failed to read the stream.');
        }

        return new CURLStringFile($contents, $file->filename() ?? '', $mimeType ?? 'application/octet-stream');
    }
}
