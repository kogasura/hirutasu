<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\LoginCodeController;
use App\Http\Controllers\Kitchen\LoginController;
use App\Http\Controllers\Kitchen\PasswordResetController;
use Illuminate\Support\Facades\Route;

/*
| 店のオーナーの入口（ログイン・新しい端末の確認コード・パスワードの再設定・設計書 §11-4 の 7・9・12・§13-2）。
| 公開の組（routes/web.php が name の頭 public. を付ける）。URL は /kitchen/... でも、ログインを見ない。
| web の middleware は bootstrap/app.php が付ける。ここで決めるのは throttle だけ。
| ログアウトはログインした人の操作なので、オーナーの組（routes/kitchen/auth.php）に置く。
*/
Route::middleware('throttle:anon_ip')->prefix('kitchen')->name('kitchen.')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    // メールと IP の組と、IP ごとの 2 つで数える
    Route::post('/login', [LoginController::class, 'store'])->middleware(['throttle:login', 'throttle:login_ip'])->name('login.store');

    // 新しい端末の確認コード（D-105）。入れる・送り直すは、待ちのアカウントごとに数える
    Route::get('/login/code', [LoginCodeController::class, 'show'])->name('login.code');
    Route::post('/login/code', [LoginCodeController::class, 'store'])->middleware('throttle:login_code')->name('login.code.store');
    Route::post('/login/code/resend', [LoginCodeController::class, 'resend'])->middleware('throttle:login_code')->name('login.code.resend');
    Route::post('/login/code/cancel', [LoginCodeController::class, 'cancel'])->name('login.code.cancel');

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
