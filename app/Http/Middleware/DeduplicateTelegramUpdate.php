<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Phptg\BotApi\Type\Update\Update;

class DeduplicateTelegramUpdate
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->is('api/webhook')) {
            return $next($request);
        }

        try {
            $update = Update::fromJson($request->getContent());
        } catch (\Throwable) {
            return $next($request);
        }

        $key = 'telegram:update:'.$update->updateId;
        if (! Cache::add($key, true, now()->addMinutes(10))) {
            return response('', 200);
        }

        try {
            $response = $next($request);
            if ($response->getStatusCode() >= 500) {
                Cache::forget($key);
            }

            return $response;
        } catch (\Throwable $e) {
            Cache::forget($key);
            throw $e;
        }
    }
}
