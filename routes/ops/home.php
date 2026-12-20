<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
| 運営者の /ops（admin-design L-4）。運営者の組（routes/web.php が auth:operator・/ops・ops. を付ける）。
| ホームの画面は無い。行き先はサイドメニュー（layouts/ops.blade.php）に並べ、/ops は現場の一覧へ送る。
*/
Route::redirect('/', '/ops/sites')->name('home');
