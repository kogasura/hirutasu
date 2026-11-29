<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\HomeController;
use Illuminate\Support\Facades\Route;

/*
| 運営者のホーム（設計書 §13-2・D-41）。運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| 下のナビは置かず、ホームに行き先の一覧を並べる。
*/
Route::get('/', HomeController::class)->name('home');
