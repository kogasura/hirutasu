<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\HomeController;
use Illuminate\Support\Facades\Route;

/*
| オーナーのホーム（設計書 §13-2・K-10・D-41）。オーナーの組（routes/web.php が /kitchen・kitchen.・ログインと店の文脈を付ける）。
*/
Route::get('/', HomeController::class)->name('home');
