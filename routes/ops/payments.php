<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\PaymentsController;
use Illuminate\Support\Facades\Route;

/*
| 決済の準備状況（設計書 §6-1 O-13・§13-2）。Stripe の env の有無だけを出す GET。
| 運営者の組（routes/web.php が auth:operator・prefix /ops・name の頭 ops. を付ける）。
*/
Route::get('/payments', PaymentsController::class)->name('payments.index');
