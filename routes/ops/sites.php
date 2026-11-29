<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\SiteController;
use Illuminate\Support\Facades\Route;

/*
| 現場の一覧・作る・直す・止める／再開（設計書 §13-2・§6-1 O-1・O-1b・O-5）。
| 運営者の組（routes/web.php が auth:operator・prefix /ops・name の頭 ops. を付ける）。
| 現場は運営の物なので、店の文脈では絞らない。{site} は id の数だけを受ける。
*/
Route::controller(SiteController::class)->prefix('sites')->name('sites.')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('/create', 'create')->name('create');
    Route::post('/', 'store')->name('store');
    Route::get('/{site}', 'show')->whereNumber('site')->name('show');
    Route::get('/{site}/edit', 'edit')->whereNumber('site')->name('edit');
    Route::put('/{site}', 'update')->whereNumber('site')->name('update');
    Route::post('/{site}/stop', 'stop')->whereNumber('site')->name('stop');
    Route::post('/{site}/resume', 'resume')->whereNumber('site')->name('resume');
});
