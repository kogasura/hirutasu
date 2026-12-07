<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\MenuController;
use Illuminate\Support\Facades\Route;

/*
| メニューの品目（設計書 §6-2 K-5・Q-43・§13-2）。オーナーの組（routes/web.php が /kitchen と name の頭 kitchen. を付ける）。
| {menuItem} は店の文脈で絞って引き直す（BelongsToKitchen の scope）。ほかの店の品目と消した品目は 404。
| 品目は見る画面（/menu/{menuItem}）と、「編集する」から開く編集する画面（/menu/{menuItem}/edit）に分ける。保存の後は見る画面へ戻す。
| 並び順（/menu/order）は一覧で動かして、品目の id を新しい順に送る（画面は fetch で送り 204・JSON でない要求は一覧へ戻す・D-59）。
*/
Route::controller(MenuController::class)->group(function (): void {
    Route::get('/menu', 'index')->name('menu');
    Route::get('/menu/create', 'create')->name('menu.create');
    Route::post('/menu', 'store')->name('menu.store');
    Route::post('/menu/order', 'order')->name('menu.order');
    Route::get('/menu/{menuItem}', 'show')->whereNumber('menuItem')->name('menu.show');
    Route::get('/menu/{menuItem}/edit', 'edit')->whereNumber('menuItem')->name('menu.edit');
    Route::put('/menu/{menuItem}', 'update')->whereNumber('menuItem')->name('menu.update');
    Route::delete('/menu/{menuItem}', 'destroy')->whereNumber('menuItem')->name('menu.destroy');
    Route::post('/menu/{menuItem}/rest', 'rest')->whereNumber('menuItem')->name('menu.rest');
});
