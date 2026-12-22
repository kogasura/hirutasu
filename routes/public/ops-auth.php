<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\LoginCodeController;
use App\Http\Controllers\Ops\LoginController;
use App\Http\Controllers\Ops\PasswordResetController;
use App\Http\Controllers\Ops\WelcomeController;
use Illuminate\Support\Facades\Route;

/*
| 運営者の入口（設計書 §11-5 の 3・4・8・§13-2）。公開の組（routes/web.php が name の頭 public. を付ける）。
| URL は /ops/... だが、ログインの前に開くので、この組に置く。
| web の middleware は bootstrap/app.php が付ける。ここで決めるのは throttle だけ。
| - ログイン・リンクを確かめる・パスワードを決める: メールと IP の組で数える（login）。ログインは IP ごとでも数える（login_ip）。
| - 再設定のメールを送る: メールごとと IP ごとで数える（password_email・password_ip）。
*/
Route::middleware('throttle:anon_ip')->prefix('ops')->name('ops.')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware(['throttle:login', 'throttle:login_ip'])->name('login.store');

    // 新しい端末の確認コード（D-105）。入れる・送り直すは、待ちのアカウントごとに数える（login_code）
    Route::get('/login/code', [LoginCodeController::class, 'show'])->name('login.code');
    Route::post('/login/code', [LoginCodeController::class, 'store'])->middleware('throttle:login_code')->name('login.code.store');
    Route::post('/login/code/resend', [LoginCodeController::class, 'resend'])->middleware('throttle:login_code')->name('login.code.resend');
    Route::post('/login/code/cancel', [LoginCodeController::class, 'cancel'])->name('login.code.cancel');

    Route::get('/forgot', [PasswordResetController::class, 'create'])->name('forgot');
    Route::post('/forgot', [PasswordResetController::class, 'store'])
        ->middleware(['throttle:password_email', 'throttle:password_ip'])
        ->name('forgot.store');

    // リンクを開いただけ（GET）では token を使わない。ボタン（POST）で確かめ、同じ画面でパスワードを決める
    Route::get('/reset', [PasswordResetController::class, 'edit'])->name('reset');
    Route::post('/reset/check', [PasswordResetController::class, 'check'])->middleware('throttle:login')->name('reset.check');
    Route::post('/reset', [PasswordResetController::class, 'update'])->middleware('throttle:login')->name('reset.store');

    Route::get('/welcome', [WelcomeController::class, 'edit'])->name('welcome');
    Route::post('/welcome/check', [WelcomeController::class, 'check'])->middleware('throttle:login')->name('welcome.check');
    Route::post('/welcome', [WelcomeController::class, 'update'])->middleware('throttle:login')->name('welcome.store');
});
