<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\HomeController;
use Illuminate\Support\Facades\Route;

/*
| 弁当屋の「今日」（設計書 §13-2・D-52）。名前（kitchen.home）と URL（/kitchen）は、ログインの後の行き先とほかのリンクが使うので変えない。
| オーナーの組（routes/web.php が /kitchen・kitchen.・ログインと店の文脈を付ける）。
*/
Route::get('/', HomeController::class)->name('home');
