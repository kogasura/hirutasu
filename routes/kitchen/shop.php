<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\CutoffController;
use App\Http\Controllers\Kitchen\DayController;
use App\Http\Controllers\Kitchen\ShopController;
use App\Http\Controllers\Kitchen\WeekdayController;
use Illuminate\Support\Facades\Route;

/*
| お店（設計書 §13-2・§6-2 K-3・K-9・D-63）。オーナーの組（routes/web.php が /kitchen・kitchen.・ログインと店の文脈を付ける）。
| 店は文脈で決まるので、route に店の id を置かない。日は JST の 'Y-m-d'（形は where、範囲は DayController が見て外なら 404）。
| 営業日の画面は /kitchen/shop の下に置く（/kitchen/day/{date} は M4 の店の当日の画面に取ってある・docs/plan/url-design.md の F）。
*/
Route::get('/shop', [ShopController::class, 'show'])->name('shop');
Route::get('/shop/edit', [ShopController::class, 'edit'])->name('shop.edit');
Route::put('/shop', [ShopController::class, 'update'])->name('shop.update');

Route::controller(DayController::class)->group(function (): void {
    Route::get('/shop/days/{date}', 'show')->where('date', '\d{4}-\d{2}-\d{2}')->name('shop.day');
    Route::post('/shop/days/{date}', 'update')->where('date', '\d{4}-\d{2}-\d{2}')->name('shop.day.update');
    Route::post('/shop/holidays', 'holidays')->name('shop.holidays');
});

Route::get('/shop/weekdays', [WeekdayController::class, 'edit'])->name('shop.weekdays');
Route::put('/shop/weekdays', [WeekdayController::class, 'update'])->name('shop.weekdays.update');

// 注文の締切（D-67・計画 docs/plan/shop-cutoff.md の C-5）
Route::get('/shop/cutoff', [CutoffController::class, 'edit'])->name('shop.cutoff');
Route::put('/shop/cutoff', [CutoffController::class, 'update'])->name('shop.cutoff.update');

// 前の休業日の画面（D-63 で廃止）。古いブックマークのために、同じ月のお店の画面へ移す
Route::get('/closures', [ShopController::class, 'closures'])->name('closures');
