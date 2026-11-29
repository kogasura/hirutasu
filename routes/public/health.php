<?php

declare(strict_types=1);

use App\Support\Heartbeat;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

/*
| 外形監視が 5 分ごとに見る口（設計書 §9-6）。公開の組（routes/web.php が name の頭 public. を付ける）。
| 心拍が全部新しければ 200・古い物が 1 つでもあれば 503（どれが古いかは返さない）・DB に繋げなければ 503。
| web の組の middleware（セッション・CSRF・クッキー）を外す。監視の度にセッションを作らない。
| routes/web.php は bootstrap/app.php で web の組に入るので、withoutMiddleware で外す。
*/
Route::get('/health', function (Heartbeat $heartbeat): JsonResponse {
    $revision = config('hirutasu.revision');
    $revision = is_string($revision) ? $revision : null;
    $launched = config('hirutasu.launched') === true;

    try {
        $status = $heartbeat->staleNames() === [] ? 'ok' : 'stale';
    } catch (QueryException|PDOException) {
        $status = 'down';
    }

    return response()->json(
        ['status' => $status, 'revision' => $revision, 'launched' => $launched],
        $status === 'ok' ? 200 : 503,
    );
})->withoutMiddleware('web')->name('health');
