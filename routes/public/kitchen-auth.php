<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\LoginController;
use App\Http\Controllers\Kitchen\PasswordResetController;
use Illuminate\Support\Facades\Route;

/*
| 店のオーナーの入口（ログイン・パスワードの再設定・設計書 §11-4 の 7・9・§13-2）。
| 公開の組（routes/web.php が name の頭 public. を付ける）。URL は /kitchen/... でも、ログインを見ない。
| web の middleware は bootstrap/app.php が付ける。ここで決めるのは throttle だけ。
| ログアウトはログインした人の操作なので、オーナーの組（routes/kitchen/auth.php）に置く。
*/
Route::middleware('throttle:anon_ip')->prefix('kitchen')->name('kitchen.')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    // メールと IP の組で数える
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');

    Route::get('/forgot', [PasswordResetController::class, 'forgot'])->name('forgot');
    // メールごとと IP ごとの 2 つで数える
    Route::post('/forgot', [PasswordResetController::class, 'sendLink'])
        ->middleware(['throttle:password_email', 'throttle:password_ip'])
        ->name('forgot.store');

    // リンクを開いた先（token を使わない）と、確かめた後のパスワードの画面
    Route::get('/reset', [PasswordResetController::class, 'show'])->name('reset');
    Route::post('/reset/check', [PasswordResetController::class, 'check'])->name('reset.check');
    Route::post('/reset', [PasswordResetController::class, 'store'])->name('reset.store');
});
