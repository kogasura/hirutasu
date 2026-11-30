<?php

declare(strict_types=1);

use App\Http\Controllers\PhotoController;
use Illuminate\Support\Facades\Route;

/*
| 品目の写真の配信（設計書 §9-9・P-12）。公開の組（routes/web.php が name の頭 public. を付ける）。
| ログインも店の文脈も見ない。publicKey だけで引く（URL の引数の名前は、レート制限が読む {token}）。
| 数えるのは IP ごと → 写真 1 枚ごと → 全体の順（1 つの IP の連打で全体の枠を使わせない）。
| web の組の middleware（セッション・CSRF・クッキー）を外す。写真を開く度にセッションを作らない。
| 引数の形はここでは緩く取り、32 字の形はコントローラで見る（違えば同じ 404）。
*/
Route::get('/p/{token}.jpg', [PhotoController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]+')
    ->middleware(['throttle:menu_image_ip', 'throttle:menu_image_key', 'throttle:menu_image_global'])
    ->withoutMiddleware('web')
    ->name('photo');
