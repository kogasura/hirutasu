<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\SiteQrController;
use Illuminate\Support\Facades\Route;

/*
| 現場と店を紐づけて QR を出す・出し直す・止める・QR の札（設計書 §13-2・§6-1 O-2・O-3・O-4・D-38・D-86・admin-design §5-4）。
| 運営者の組（routes/web.php が auth:operator・prefix /ops・name の頭 ops. を付ける）。
| 紐づけるのは現場の側（sites/{site}/qrs）からも店の側（kitchens/{kitchen}/qrs）からも。出した・出し直した後は札（GET）へ送る（PRG）。
| {site}・{kitchen}・{qr} は id の数だけを受ける。{kitchen} は route のモデルの解決で引く（消した店は 404）。
| {qr} がその現場の QR でなければ 404（コントローラで見る）。
*/
Route::controller(SiteQrController::class)->group(function (): void {
    Route::prefix('sites/{site}/qrs')->name('sites.qrs.')->whereNumber(['site', 'qr'])->group(function (): void {
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'issue')->name('issue');
        Route::get('/{qr}/card', 'card')->name('card');
        Route::post('/{qr}/reissue', 'reissue')->name('reissue');
        Route::post('/{qr}/stop', 'stop')->name('stop');
    });

    Route::prefix('kitchens/{kitchen}/qrs')->name('kitchens.qrs.')->whereNumber('kitchen')->group(function (): void {
        Route::get('/create', 'createForKitchen')->name('create');
        Route::post('/', 'issueForKitchen')->name('store');
    });
});
