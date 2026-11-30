<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\MenuPhotoController;
use Illuminate\Support\Facades\Route;

/*
| 品目の写真（設計書 §6-2 K-7・§13-2）。オーナーの組（routes/web.php が /kitchen と name の頭 kitchen. を付ける）。
| {menuItem} は店の文脈で絞って引き直す（BelongsToKitchen の scope）。ほかの店の品目と消した品目は 404。
| POST は上げる（無ければ）と替える（あれば）。DELETE は消す。
*/
Route::controller(MenuPhotoController::class)->group(function (): void {
    Route::get('/menu/{menuItem}/photo', 'show')->whereNumber('menuItem')->name('menu.photo');
    Route::post('/menu/{menuItem}/photo', 'store')->whereNumber('menuItem')->name('menu.photo.store');
    Route::delete('/menu/{menuItem}/photo', 'destroy')->whereNumber('menuItem')->name('menu.photo.destroy');
});
