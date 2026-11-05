<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function () {
    File::cleanDirectory(storage_path('app/tmp'));
})->hourly();

Schedule::command('ytdlp:update')
    ->dailyAt('03:00')
    ->when(fn () => config('ytdlp.auto_update'))
    ->withoutOverlapping();
