<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\KitchenSuspensionController;
use App\Http\Controllers\Ops\OwnerLoginController;
use Illuminate\Support\Facades\Route;

/*
| 店を止める／再開（O-6）・オーナーのログインを止める／戻す（O-7）（設計書 §6-1）。
| 運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| {kitchen} は id の数だけを受け、route のモデルの解決で引く（店は店の持ち物ではない・消した店は 404）。
*/
Route::prefix('kitchens/{kitchen}')->name('kitchens.')->whereNumber('kitchen')->group(function (): void {
    Route::post('/suspend', [KitchenSuspensionController::class, 'suspend'])->name('suspend');
    Route::post('/resume', [KitchenSuspensionController::class, 'resume'])->name('resume');
    Route::post('/owner-login/disable', [OwnerLoginController::class, 'disable'])->name('owner_login.disable');
    Route::post('/owner-login/enable', [OwnerLoginController::class, 'enable'])->name('owner_login.enable');
});
