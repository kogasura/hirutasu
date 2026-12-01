<?php

declare(strict_types=1);

use App\Http\Controllers\Guest\LegalController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

/*
| 特商法の表記とプライバシー（設計書 §6-3 G-7・§13-2）。公開の組（routes/web.php が name の頭 public. を付ける）。
| ログインを見ない固定の URL。web の middleware は bootstrap/app.php が付ける。ここで決めるのは throttle だけ。
| サービス全体の物なので /g/ の外に置く（/g/ は作業員のトークンの画面だけ・docs/plan/url-design.md §3 の I）。
| route 名（public.guest.legal・public.guest.privacy）は前のまま。画面のリンクは route 名で組むので変わらない。
| 前の URL（/g/legal・/g/privacy）は 301 で新しい URL へ送る。この 2 本は guest.php（/g/{token}）より先に読まれる（名前の順）。
| 吸われても /g/{token} の一律 404 になるだけで、tests/Guard/RouteCoverageTest.php が見つける。
*/
Route::middleware('throttle:anon_ip')->name('guest.')->group(function (): void {
    Route::get('/legal', [LegalController::class, 'legal'])->name('legal');
    Route::get('/privacy', [LegalController::class, 'privacy'])->name('privacy');

    Route::get('/g/legal', fn (): RedirectResponse => redirect()->route('public.guest.legal', status: 301))
        ->name('legal.moved');
    Route::get('/g/privacy', fn (): RedirectResponse => redirect()->route('public.guest.privacy', status: 301))
        ->name('privacy.moved');
});
