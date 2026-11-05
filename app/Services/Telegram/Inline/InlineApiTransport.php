<?php

namespace App\Services\Telegram\Inline;

use Illuminate\Support\Facades\Http;
use Phptg\BotApi\Transport\ApiResponse;
use Phptg\BotApi\Transport\CurlTransport;
use Phptg\BotApi\Transport\TransportInterface;

class InlineApiTransport implements TransportInterface
{
    public function __construct(private InlineRequestContext $context) {}

    public function get(string $url): ApiResponse
    {
        $response = Http::connectTimeout(1)->timeout(max(0.1, min(2, $this->context->remaining())))->get($url);

        return new ApiResponse($response->status(), $response->body());
    }

    public function post(string $url, string $body, array $headers): ApiResponse
    {
        $response = Http::connectTimeout(1)->timeout(max(0.1, min(2, $this->context->remaining())))
            ->withHeaders($headers)->withBody($body, $headers['Content-Type'] ?? 'application/json')->post($url);

        return new ApiResponse($response->status(), $response->body());
    }

    public function postWithFiles(string $url, array $data, array $files): ApiResponse
    {
        return (new CurlTransport)->postWithFiles($url, $data, $files);
    }

    public function downloadFile(string $url): mixed
    {
        return (new CurlTransport)->downloadFile($url);
    }
}
