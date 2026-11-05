<?php

use App\Http\Controllers\StreamController;
use App\Jobs\Telegram\HandleUpdateJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/soundcloud/stream/{hash}', [StreamController::class, 'stream'])
    ->where('hash', '.*')->middleware('throttle:120,1')->name('soundcloud.stream');

// Keep a stable webhook URL while Telepath's internal routes evolve.
Route::post('/api/webhook', function (Request $request) {
    HandleUpdateJob::dispatch($request->getContent());

    return response('', 200);
});
