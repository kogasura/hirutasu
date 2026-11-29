<?php

declare(strict_types=1);

use App\Http\Controllers\Kitchen\MenuController;
use Illuminate\Support\Facades\Route;

/*
| メニューの品目（設計書 §6-2 K-5・Q-43・§13-2）。オーナーの組（routes/web.php が /kitchen と name の頭 kitchen. を付ける）。
| {item} は店の文脈で絞って引き直す（BelongsToKitchen の scope）。ほかの店の品目と消した品目は 404。
*/
Route::controller(MenuController::class)->group(function (): void {
    Route::get('/menu', 'index')->name('menu');
    Route::get('/menu/create', 'create')->name('menu.create');
    Route::post('/menu', 'store')->name('menu.store');
    Route::get('/menu/{item}/edit', 'edit')->whereNumber('item')->name('menu.edit');
    Route::put('/menu/{item}', 'update')->whereNumber('item')->name('menu.update');
    Route::delete('/menu/{item}', 'destroy')->whereNumber('item')->name('menu.destroy');
    Route::post('/menu/{item}/rest', 'rest')->whereNumber('item')->name('menu.rest');
});
