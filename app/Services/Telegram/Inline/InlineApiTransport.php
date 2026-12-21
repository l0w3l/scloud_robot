<?php

namespace App\Services\Telegram\Inline;

use App\Services\Telegram\TimeoutTransport;
use Illuminate\Support\Facades\Http;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\TransportInterface;

class InlineApiTransport implements TransportInterface
{
    public function __construct(private InlineRequestContext $context) {}

    public function get(string $url): ApiResponse
    {
        $response = Http::connectTimeout(1)->timeout(max(0.1, min(2, $this->context->remaining())))->get($url);

        return new ApiResponse($response->status(), $response->body());
    }

    public function longPoll(string $url, int $timeout): ApiResponse
    {
        return $this->longTransport()->longPoll($url, $timeout);
    }

    public function post(string $url, string $body, array $headers): ApiResponse
    {
        $response = Http::connectTimeout(1)->timeout(max(0.1, min(2, $this->context->remaining())))
            ->withHeaders($headers)->withBody($body, $headers['Content-Type'] ?? 'application/json')->post($url);

        return new ApiResponse($response->status(), $response->body());
    }

    public function postWithFiles(string $url, array $data, array $files): ApiResponse
    {
        return $this->longTransport()->postWithFiles($url, $data, $files);
    }

    public function downloadFile(string $url): mixed
    {
        return $this->longTransport()->downloadFile($url);
    }

    private function longTransport(): TimeoutTransport
    {
        return new TimeoutTransport(
            connectTimeout: 5,
            requestTimeout: 30,
            uploadTimeout: (float) config('services.telegram.upload_timeout', 180),
        );
    }
}
