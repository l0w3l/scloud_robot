<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('media:cleanup')
    ->hourly()
    ->withoutOverlapping(10);

Schedule::command('ytdlp:update')
    ->cron((string) config('ytdlp.update_cron', '17 */6 * * *'))
    ->when(fn () => (bool) config('ytdlp.auto_update'));
