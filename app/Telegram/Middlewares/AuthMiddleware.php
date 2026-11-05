<?php

declare(strict_types=1);

namespace App\Telegram\Middlewares;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Lowel\Telepath\Exceptions\UpdateNotFoundInCurrentContextException;
use Lowel\Telepath\Exceptions\UserNotFoundInCurrentContextException;
use Lowel\Telepath\Facades\Extrasense;

class AuthMiddleware
{
    public function handle(Request $request, \Closure $next)
    {
        try {
            /** @var User */
            $user = Auth::guard('telegram')->user();

            $tgUser = Extrasense::user();

            $user->update([
                'first_name' => $tgUser->firstName,
                'last_name' => $tgUser->lastName,
                'username' => $tgUser->username,
            ]);
        } catch (UserNotFoundInCurrentContextException|UpdateNotFoundInCurrentContextException $e) {
            $tgUser = Extrasense::user();

            User::firstOrCreate(['telegram_id' => $tgUser->id], [
                'first_name' => $tgUser->firstName,
                'last_name' => $tgUser->lastName,
                'username' => $tgUser->username,
                'language_code' => $tgUser->languageCode ?? 'en',
                'telegram_id' => $tgUser->id,
                'is_bot' => $tgUser->isBot,
            ]);

            $user = Auth::guard('telegram')->user();
        }

        if (! $user->is_bot) {
            return $next($request);
        }

        return response(status: 200);
    }
}
