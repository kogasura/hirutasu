<?php

declare(strict_types=1);

use App\Http\Controllers\Guest\LegalController;
use Illuminate\Support\Facades\Route;

/*
| 特商法の表記とプライバシー（設計書 §6-3 G-7・§13-2）。公開の組（routes/web.php が name の頭 public. を付ける）。
| ログインを見ない固定の URL。web の middleware は bootstrap/app.php が付ける。ここで決めるのは throttle だけ。
| このファイルは guest.php（/g/{token}）より先に読まれる（名前の順）。/g/legal・/g/privacy はトークンに吸われない。
*/
Route::middleware('throttle:anon_ip')->prefix('g')->name('guest.')->group(function (): void {
    Route::get('/legal', [LegalController::class, 'legal'])->name('legal');
    Route::get('/privacy', [LegalController::class, 'privacy'])->name('privacy');
});
