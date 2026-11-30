<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\LoginController;
use Illuminate\Support\Facades\Route;

/*
| 店のオーナーのログアウト（設計書 §11-4 の 9）。オーナーの組（routes/web.php が /kitchen・kitchen.・auth:kitchen・kitchen.context を付ける）。
*/
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
