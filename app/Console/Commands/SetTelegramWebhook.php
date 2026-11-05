<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\TelegramBotApi;

class SetTelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook';

    protected $description = 'Register HTTPS Telegram webhook with secret header verification';

    public function handle(TelegramBotApi $api): int
    {
        $secret = config('telepath.hook.secret');
        $url = rtrim(config('app.url'), '/').'/api/webhook';
        if (! is_string($secret) || ! preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $secret) || ! str_starts_with($url, 'https://')) {
            $this->error('Set HTTPS APP_URL and TELEPATH_WEBHOOK_SECRET (1–256 letters, digits, _ or -).');

            return self::FAILURE;
        }
        $result = $api->setWebhook(url: $url, secretToken: $secret, dropPendingUpdates: false);
        if ($result instanceof FailResult) {
            $this->error('Telegram rejected webhook registration.');

            return self::FAILURE;
        }
        $this->info('Webhook registered with secret verification.');

        return self::SUCCESS;
    }
}
