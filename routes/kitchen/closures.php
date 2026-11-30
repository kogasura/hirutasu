<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\ClosureController;
use Illuminate\Support\Facades\Route;

/*
| 休業日（設計書 §6-2 K-9・Q-04・§13-2）。オーナーの組（routes/web.php が /kitchen と name の頭 kitchen. を付ける）。
| 行の id を route で受けない（日付と月は入力で受け、店の文脈の行だけを引く）。
*/
Route::controller(ClosureController::class)->group(function (): void {
    Route::get('/closures', 'index')->name('closures');
    Route::post('/closures/toggle', 'toggle')->name('closures.toggle');
    Route::post('/closures/holidays', 'holidays')->name('closures.holidays');
});
