<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\LegalController;
use Illuminate\Support\Facades\Route;

/*
| 表記（売り手の版の一覧・版を足す・設計書 §13-2・§6-1 O-12・§10-3）。
| 運営者の組（routes/web.php が auth:operator・prefix /ops・name の頭 ops. を付ける）。
| 版は足すだけ。直す・消す route は置かない。
*/
Route::controller(LegalController::class)->prefix('legal')->name('legal.')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('/create', 'create')->name('create');
    Route::post('/', 'store')->name('store');
});
