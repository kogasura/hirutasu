<?php

declare(strict_types=1);

use App\Http\Controllers\Guest\MenuController;
use App\Http\Controllers\Guest\OrderController;
use Illuminate\Support\Facades\Route;

/*
| 注文者の入口（G-01・/g/{QR のトークン}・設計書 §13-2・§11-1）。公開の組（routes/web.php が name の頭 public. を付ける）。
| ログインを見ない。web の middleware は bootstrap/app.php が付ける。ここで決めるのは throttle だけ。
| 数える順は IP（anon_ip）・ログインした人（user）→ QR のトークンのハッシュ（guest_qr）。どれも表を引く前（M3 の計画 A-12）。
| でたらめなトークンは毎回別の数えになるので、IP で止める。anon_ip はログインした要求を数えないので、その要求は user で止める
| （kitchen・ops の組と同じ組み合わせ）。1 つの IP で QR の数えを使い切れない（429 になった段より後は数えない）。
| このファイルは guest-legal.php の後に読まれる（名前の順）。/g/legal・/g/privacy はトークンに吸われない。
| 引数の形はここでは緩く取り、16 字（小文字にそろえる）と、16 字にする前の 32 字の形は GuestAccess で見る（違えば同じ 404）。
| 同じ URL への POST は注文の作成（G-2・M3 の計画 PR-8）。数えは入口と同じ（QR のトークンごとは menu・create で 1 つ・設計書 §6-5）。
| POST だけは、IP ごとに 10 分の回数（order_create_ip）も数える。止めた要求で QR の数えを使わないように guest_qr の前に置く。
| CSRF は web の middleware が見る。
*/
Route::get('/g/{token}', [MenuController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]+')
    ->middleware(['throttle:anon_ip', 'throttle:user', 'throttle:guest_qr'])
    ->name('guest.menu');

Route::post('/g/{token}', [OrderController::class, 'store'])
    ->where('token', '[A-Za-z0-9_-]+')
    ->middleware(['throttle:anon_ip', 'throttle:user', 'throttle:order_create_ip', 'throttle:guest_qr'])
    ->name('guest.order.create');
