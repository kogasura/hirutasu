<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\WelcomeController;
use Illuminate\Support\Facades\Route;

/*
| 登録の続き・パスワードを決める（設計書 §11-4 の 5・6）。公開の組（routes/web.php が name の頭 public. を付ける）。
| GET は token を確かめず、ボタンだけを出す（メールの安全の検査が開いても使い切らない）。
| POST は token の総当たりを抑えるため、throttle:password_ip も付ける。
*/
Route::middleware('throttle:anon_ip')->group(function (): void {
    Route::get('/kitchen/welcome', [WelcomeController::class, 'show'])->name('kitchen.welcome');

    Route::middleware('throttle:password_ip')->group(function (): void {
        Route::post('/kitchen/welcome', [WelcomeController::class, 'check'])->name('kitchen.welcome.check');
        Route::post('/kitchen/welcome/password', [WelcomeController::class, 'password'])->name('kitchen.welcome.password');
    });
});
