<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\SiteQrController;
use Illuminate\Support\Facades\Route;

/*
| 現場に店を割り当てて QR を出す・QR を止める（設計書 §13-2・§6-1 O-2・O-3・O-4・D-38）。
| 運営者の組（routes/web.php が auth:operator・prefix /ops・name の頭 ops. を付ける）。
| 出すの返事は札の画面（URL はこの返事でだけ出す・PRG にしない）。止めるは現場の詳細へ戻す（PRG）。
| {site}・{qr} は id の数だけを受ける。{qr} がその現場の QR でなければ 404（コントローラで見る）。
*/
Route::controller(SiteQrController::class)->prefix('sites/{site}/qrs')->name('sites.qrs.')
    ->whereNumber(['site', 'qr'])->group(function (): void {
        Route::post('/', 'issue')->name('issue');
        Route::post('/{qr}/stop', 'stop')->name('stop');
    });
