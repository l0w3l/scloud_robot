<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class VerifyTelegramWebhook
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->is('api/webhook') || $request->is('telepath/*')) {
            $secret = config('telepath.hook.secret');
            abort_unless(is_string($secret) && $secret !== '', 503);
            abort_unless(hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);
        }

        return $next($request);
    }
}
