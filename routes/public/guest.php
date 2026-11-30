<?php

declare(strict_types=1);

use App\Http\Controllers\Guest\MenuController;
use Illuminate\Support\Facades\Route;

/*
| 注文者の入口（G-01・/g/{QR のトークン}・設計書 §13-2・§11-1）。公開の組（routes/web.php が name の頭 public. を付ける）。
| ログインを見ない。web の middleware は bootstrap/app.php が付ける。ここで決めるのは throttle だけ。
| 数える順は IP（anon_ip）→ QR のトークンのハッシュ（guest_qr）。どちらも表を引く前（M3 の計画 A-12）。
| でたらめなトークンは毎回別の数えになるので、IP で止める。1 つの IP で QR の数えを使い切れない（429 になった段より後は数えない）。
| このファイルは guest-legal.php の後に読まれる（名前の順）。/g/legal・/g/privacy はトークンに吸われない。
| 引数の形はここでは緩く取り、32 字の形は GuestAccess で見る（違えば同じ 404）。
*/
Route::get('/g/{token}', [MenuController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]+')
    ->middleware(['throttle:anon_ip', 'throttle:guest_qr'])
    ->name('guest.menu');
