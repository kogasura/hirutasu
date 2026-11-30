<?php

declare(strict_types=1);

use App\Http\Controllers\PhotoController;
use Illuminate\Support\Facades\Route;

/*
| 品目の写真の配信（設計書 §9-9・P-12）。公開の組（routes/web.php が name の頭 public. を付ける）。
| ログインも店の文脈も見ない。publicKey だけで引く（URL の引数の名前は、レート制限が読む {token}）。
| 数える順は IP → 写真 1 枚 → 全体（429 になった段より後の数えは増えない）。
| web の組の middleware（セッション・CSRF・クッキー）を外す。写真を開く度にセッションを作らない。
| 引数の形はここでは緩く取り、32 字の形はコントローラで見る（違えば同じ 404）。
*/
Route::get('/p/{token}.jpg', [PhotoController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]+')
    ->middleware(['throttle:menu_image_ip', 'throttle:menu_image_key', 'throttle:menu_image_global'])
    ->withoutMiddleware('web')
    ->name('photo');
