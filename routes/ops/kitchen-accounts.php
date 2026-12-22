<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\KitchenAccountController;
use Illuminate\Support\Facades\Route;

/*
| 店のアカウント（オーナーのログイン）の一覧と、停止／再開（ユーザー管理の「お店」・設計書 §6-1 O-7）。
| 運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| {kitchenAccount} は id の数だけを受け、route のモデルの解決で引く（消したアカウントは 404・消した店のアカウントも controller が 404）。
| POST の URL の query は一覧の条件（戻るときに付ける）。
*/
Route::controller(KitchenAccountController::class)->prefix('kitchen-accounts')->name('kitchen_accounts.')->whereNumber('kitchenAccount')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/{kitchenAccount}/disable', 'disable')->name('disable');
    Route::post('/{kitchenAccount}/enable', 'enable')->name('enable');
});
