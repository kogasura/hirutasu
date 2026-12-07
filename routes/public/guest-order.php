<?php

declare(strict_types=1);

use App\Http\Controllers\Guest\OrderCancelController;
use App\Http\Controllers\Guest\OrderStatusController;
use Illuminate\Support\Facades\Route;

/*
| 注文者の完了画面（G-02・/g/order/{完了画面のトークン}・設計書 §13-2・§6-3 G-4・M3 の計画 PR-10a）と、
| その読み直しの JSON（確認中の間だけ public/js/order.js の orderStatus が GET で読む・§13-3）と、
| 取消（G-03・POST・完了画面の中の <x-confirm-twice> が送る・PRG で完了画面へ戻す・M3 の計画 PR-12）。
| 公開の組（routes/web.php が name の頭 public. を付ける）。ログインを見ない。web の middleware は bootstrap/app.php が付ける。
| ここで決めるのは throttle だけ。数える順は IP（anon_ip）・ログインした人（user）→ 完了画面のトークンのハッシュ（guest_order）。
| どれも表を引く前。でたらめなトークンは毎回別の数えになるので、IP で止める（guest.php と同じ組み合わせ・計画 A-12）。
| このファイルは guest.php（/g/{token}）より先に読まれる（名前の順）。/g/order/... はトークンに吸われない。
| 引数の形はここでは緩く取り、32 字の形は GuestOrderView で見る（違えば同じ 404）。
*/
Route::middleware(['throttle:anon_ip', 'throttle:user', 'throttle:guest_order'])
    ->prefix('g/order')
    ->where(['token' => '[A-Za-z0-9_-]+'])
    ->group(function (): void {
        Route::get('/{token}', [OrderStatusController::class, 'show'])
            ->name('guest.order');
        Route::get('/{token}/status', [OrderStatusController::class, 'status'])
            ->name('guest.order.status');
        Route::post('/{token}/cancel', [OrderCancelController::class, 'store'])
            ->name('guest.order.cancel');
    });
