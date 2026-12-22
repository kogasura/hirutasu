<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\KitchenAccountController;
use App\Http\Controllers\Ops\KitchenInvitationController;
use Illuminate\Support\Facades\Route;

/*
| 店のアカウント（オーナーのログイン）の一覧・停止／再開・招待と送り直し（店の「アカウントと招待」・設計書 §6-1 O-7）。
| 運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| {kitchenAccount} は id の数だけを受け、route のモデルの解決で引く（消したアカウントは 404・消した店のアカウントも controller が 404）。
| POST の URL の query は一覧の条件（戻るときに付ける）。
| {signup} は招待の行（kitchen_signups）の id。自分で登録した行は controller が 404。
| 送り直しのメソッドは resend と名付けない（routes/ops/operators.php の注記）。
*/
Route::controller(KitchenAccountController::class)->prefix('kitchen-accounts')->name('kitchen_accounts.')->whereNumber('kitchenAccount')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/{kitchenAccount}/disable', 'disable')->name('disable');
    Route::post('/{kitchenAccount}/enable', 'enable')->name('enable');
});

Route::controller(KitchenInvitationController::class)->prefix('kitchen-accounts/invitations')->name('kitchen_accounts.invitations.')->whereNumber('signup')->group(function (): void {
    Route::post('/', 'store')->name('store');
    Route::post('/{signup}/resend', 'resendInvite')->name('resend');
});
