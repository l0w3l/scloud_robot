<?php

use App\Http\Middleware\DeduplicateTelegramUpdate;
use App\Http\Middleware\VerifyTelegramWebhook;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(VerifyTelegramWebhook::class);
        $middleware->append(DeduplicateTelegramUpdate::class);
        $middleware->preventRequestForgery(except: ['api/webhook', 'telepath/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
