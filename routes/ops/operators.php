<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\OperatorController;
use Illuminate\Support\Facades\Route;

/*
| 運営者の一覧・招待・名前の変更・招待の送り直し・止める／戻す（設計書 §13-2・§11-5）。
| 運営者の組（routes/web.php が auth:operator・prefix /ops・name の頭 ops. を付ける）。
| {operator} は id の数だけを受け、route のモデルの解決で引く（止めた運営者も引ける）。
| 止める口（disable）は残してあるが、今は画面にボタンを出さない（ユーザーの決定 2026-12-22）。
| 送り直しのメソッドは resend と名付けない。Resend の SDK のクラス（Resend）と同じ名前だと、Laravel がクラスと見て controller を付けない。
*/
Route::controller(OperatorController::class)->prefix('operators')->name('operators.')->whereNumber('operator')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('/{operator}/edit', 'edit')->name('edit');
    Route::put('/{operator}', 'update')->name('update');
    Route::post('/{operator}/resend', 'resendInvite')->name('resend');
    Route::post('/{operator}/disable', 'disable')->name('disable');
    Route::post('/{operator}/enable', 'enable')->name('enable');
});
