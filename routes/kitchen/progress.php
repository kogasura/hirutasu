<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\ProgressController;
use Illuminate\Support\Facades\Route;

/*
| 進み具合の操作（設計書 K-11）。オーナーの組（routes/web.php が /kitchen・kitchen.・ログインと店の文脈を付ける）。
| 店は文脈で決まるので、route に店の id を置かない。{date} は JST の 'Y-m-d'、{site} は現場の id（この店がその日に届ける現場だけ・違えば 404）。
*/
Route::controller(ProgressController::class)->prefix('/day/{date}')->where(['date' => '\d{4}-\d{2}-\d{2}'])->group(function (): void {
    Route::post('/accept', 'accept')->name('day.accept');
    Route::post('/cook', 'cook')->name('day.cook');
    Route::post('/sites/{site}/deliver', 'deliver')->whereNumber('site')->name('day.deliver');
});
