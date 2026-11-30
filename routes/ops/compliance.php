<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\KitchenComplianceController;
use Illuminate\Support\Facades\Route;

/*
| 店の取り決め・営業許可・保険の記録と、写真の枠（設計書 §6-1 O-21・D-39・Q-25）。
| 運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| {kitchen} は route のモデルの解決で引く（店は店の持ち物ではない）。消した店は 404。
*/
Route::controller(KitchenComplianceController::class)->prefix('kitchens/{kitchen}')->name('kitchens.')->whereNumber('kitchen')->group(function (): void {
    Route::get('/compliance', 'edit')->name('compliance.edit');
    Route::put('/compliance', 'update')->name('compliance.update');
    Route::put('/image-quota', 'updateImageQuota')->name('image_quota.update');
});
