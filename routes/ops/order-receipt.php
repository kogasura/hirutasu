<?php

declare(strict_types=1);

use App\Http\Controllers\Ops\OrderReceiptController;
use Illuminate\Support\Facades\Route;

/*
| 注文の領収書を開く（設計書 §6-1 O-22・§13-2・M3 の計画 PR-13）。運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| 1 件の領収書を開く口だけ。注文の一覧（O-9）は M4。開いたら監査に 1 行書く（OrderReceiptView）。
| {order} は id の数だけを受ける。注文は店の持ち物（BelongsToKitchen）なので、route のモデルの解決で引かない（店の文脈が無い）。
*/
Route::get('/orders/{order}/receipt', OrderReceiptController::class)->whereNumber('order')->name('orders.receipt');
