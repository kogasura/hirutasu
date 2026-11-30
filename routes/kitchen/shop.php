<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\ShopController;
use Illuminate\Support\Facades\Route;

/*
| お店（設計書 §13-2・§6-2 K-3・K-9）。オーナーの組（routes/web.php が /kitchen・kitchen.・ログインと店の文脈を付ける）。
| 店は文脈で決まるので、route に店の id を置かない。
*/
Route::get('/shop', [ShopController::class, 'show'])->name('shop');
Route::put('/shop', [ShopController::class, 'update'])->name('shop.update');
