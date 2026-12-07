<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\TomorrowController;
use App\Http\Controllers\Kitchen\TomorrowLimitsController;
use Illuminate\Support\Facades\Route;

/*
| 弁当屋の「明日」（設計書 §13-2・K-10・D-52）。オーナーの組（routes/web.php が /kitchen・kitchen.・ログインと店の文脈を付ける）。
| 次のお弁当の日は今から決まるので、route に日付も店の id も置かない。
| 品目ごとの 1 日の上限（D-65）は、同じ画面からまとめて保存する（POST・PRG）。
*/
Route::get('/tomorrow', TomorrowController::class)->name('tomorrow');
Route::post('/tomorrow/limits', TomorrowLimitsController::class)->name('tomorrow.limits');
