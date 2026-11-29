<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
| トップの画面。公開の組（routes/web.php が name の頭 public. を付ける）。
*/
Route::middleware(['web', 'throttle:anon_ip'])->group(function (): void {
    Route::get('/', function () {
        return view('welcome');
    })->name('home');
});
