<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\LoginController;
use Illuminate\Support\Facades\Route;

/*
| 運営者のログアウト（設計書 §11-5）。運営者の組（routes/web.php が /ops・ops.・auth:operator を付ける）。
*/
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
