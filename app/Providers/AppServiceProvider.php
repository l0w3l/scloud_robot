<?php

namespace App\Providers;

use App\Auth\TelegramGuard;
use App\Services\Telegram\Inline\InlineApiTransport;
use App\Services\Telegram\Inline\InlineRequestContext;
use App\Services\Telegram\TimeoutTransport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Lowel\Telepath\Facades\Extrasense;
use Phptg\BotApi\TelegramBotApi;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(InlineRequestContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->bind(TelegramBotApi::class, function () {
            $inline = app(InlineRequestContext::class)->active();

            return new TelegramBotApi(
                token: Extrasense::profile()->token,
                baseUrl: config('telepath.base_uri'),
                transport: $inline
                    ? app(InlineApiTransport::class)
                    : new TimeoutTransport(
                        connectTimeout: 5,
                        requestTimeout: (float) config('services.telegram.request_timeout', 30),
                        uploadTimeout: (float) config('services.telegram.upload_timeout', 180),
                    ),
                logger: ! $inline && (bool) config('telepath.log_api_calls', false) ? logger() : null,
            );
        });
        // Inline media URLs must stay public HTTPS behind a TLS reverse proxy.
        if ($this->app->isProduction() && str_starts_with(config('app.url'), 'https://')) {
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme('https');
        }

        Auth::extend('scdl-telegram', function ($app, $name, array $config) {
            return new TelegramGuard(
                Auth::createUserProvider($config['provider']),
                $app['request']
            );
        });
    }
}
