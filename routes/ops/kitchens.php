<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\KitchenController;
use Illuminate\Support\Facades\Route;

/*
| 店の一覧・詳細・オーナーの連絡先（設計書 §13-2・§6-1 O-16）。運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| {kitchen} は route のモデルの解決で引く（店は店の持ち物ではない・BelongsToKitchen ではない）。
*/
Route::get('/kitchens', [KitchenController::class, 'index'])->name('kitchens.index');
Route::get('/kitchens/{kitchen}', [KitchenController::class, 'show'])->whereNumber('kitchen')->name('kitchens.show');
Route::post('/kitchens/{kitchen}/owner-contact', [KitchenController::class, 'ownerContact'])->whereNumber('kitchen')->name('kitchens.owner_contact');
