<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\DailyMenuController;
use Illuminate\Support\Facades\Route;

/*
| 日替わり（設計書 §6-2 K-6・D-41）。オーナーの組（routes/web.php が /kitchen と name の頭 kitchen. を付ける）。
| 月表は ?month=YYYY-MM（無ければ今月）。保存はその月の品名をまとめて 1 回で送る。
*/
Route::controller(DailyMenuController::class)->group(function (): void {
    Route::get('/daily', 'show')->name('daily');
    Route::put('/daily', 'update')->name('daily.update');
});
