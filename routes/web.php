<?php

use App\Http\Controllers\StreamController;
use App\Services\Telegram\Inline\InlineAnswer;
use App\Services\Telegram\Inline\InlineRequestContext;
use App\Services\Telegram\Inline\SupersededInlineRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Lowel\Telepath\Core\Router\TelegramDispatcher;
use Phptg\BotApi\Type\Update\Update;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/soundcloud/stream/{hash}', [StreamController::class, 'stream'])
    ->where('hash', '.*')->middleware('throttle:120,1')->name('soundcloud.stream');

// Inline queries are interactive HTTP requests; only downloads enter a queue.
Route::post('/api/webhook', function (Request $request) {
    $update = Update::fromJson($request->getContent());
    $dispatch = fn () => app(TelegramDispatcher::class)->dispatch($update);

    return $update->inlineQuery !== null
        ? app(InlineRequestContext::class)->run($update, function () use ($dispatch, $update) {
            try {
                return $dispatch();
            } catch (SupersededInlineRequest) {
                return response('', 200);
            } catch (Throwable $e) {
                report($e);
                app(InlineAnswer::class)->send($update->inlineQuery->id, []);

                return response('', 200);
            }
        })
        : $dispatch();
});
