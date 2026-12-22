<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\SignupController;
use Illuminate\Support\Facades\Route;

/*
| 店の登録の入口（設計書 §11-4 の 1〜4・§6-2 K-1・§13-2）。公開の組（routes/web.php が name の頭 public. を付ける）。
| web の middleware は bootstrap/app.php が付ける。ここで決めるのは throttle だけ。
| POST は IP ごと（signup_ip）と全体（signup_global）で数え、超えたら 429。
| メールごと（signup_email）は middleware に付けない。超えても 429 を見せず、同じ返事で黙って送らない
| （数えるのは SignupController。429 を見せると、そのメールで誰かが登録を試したことが分かる）。
| 登録の画面・POST・「メールを送りました」は、config の hirutasu.kitchen_self_signup が true でなければ 404（D-101）。
| 閉じる middleware は throttle より前に動く（bootstrap/app.php の優先の並び・閉じている間は数えない）。
| 同意の文（terms）は招待でも使うので閉じない。
*/
Route::middleware('throttle:anon_ip')->group(function (): void {
    Route::middleware('kitchen.self_signup')->group(function (): void {
        Route::get('/kitchen/signup', [SignupController::class, 'create'])->name('kitchen.signup');

        Route::post('/kitchen/signup', [SignupController::class, 'store'])
            ->middleware(['throttle:signup_ip', 'throttle:signup_global'])
            ->name('kitchen.signup.store');

        Route::get('/kitchen/signup/sent', [SignupController::class, 'sent'])->name('kitchen.signup.sent');
    });

    Route::get('/kitchen/terms', [SignupController::class, 'terms'])->name('kitchen.terms');
});
