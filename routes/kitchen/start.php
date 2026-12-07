<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\StartController;
use Illuminate\Support\Facades\Route;

/*
| お店を始める（設計書 §6-2 K-2）。オーナーの組（routes/web.php が /kitchen・kitchen.・ログインと店の文脈を付ける）。
| 店は文脈で決まるので、route に店の id を置かない。店の側の公開を出す・外す口は D-62 で廃止した。
*/
Route::get('/start', [StartController::class, 'show'])->name('start');
Route::post('/start', [StartController::class, 'store'])->name('start.store');
