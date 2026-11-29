<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\SetupController;
use Illuminate\Support\Facades\Route;

/*
| はじめの情報（設計書 §13-2・§11-4 の 6・K-4）。オーナーの組（routes/web.php が /kitchen・kitchen.・ログインと店の文脈を付ける）。
*/
Route::get('/setup', [SetupController::class, 'show'])->name('setup');
Route::post('/setup', [SetupController::class, 'store'])->name('setup.store');
