<?php

declare(strict_types=1);

use App\Support\Heartbeat;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/*
| 見本の部品の一覧（目で確かめる用）。手元（APP_ENV=local）のときだけ置く。本番とテストの route には無い。
| POST は部品の form の送り先。押した部品の知らせを flash に入れて戻す（PRG と「取り消す」を目で見る用）。
*/
if (app()->environment('local')) {
    Route::view('/__ui', 'dev.ui');
    Route::post('/__ui', function (Request $request): RedirectResponse {
        $demo = $request->string('demo')->toString();
        $demo = in_array($demo, ['action', 'toggle', 'confirm', 'field'], true) ? $demo : 'action';

        if ($demo === 'field') {
            // 入力の部品のエラーの見え方を見る（戻ると前の入力とエラーの文が出る）
            $request->validate(['price' => ['required', 'integer']], [
                'price.required' => '値段を入れてください',
                'price.integer' => '値段を数字で入れてください',
            ]);
        }

        return redirect('/__ui')->with('notice', [
            'for' => $demo,
            'text' => $demo === 'toggle' ? '休みにしました' : '送りました',
            'undo' => url('/__ui'),
            'tone' => $demo === 'toggle' ? 'quiet' : 'ok',
        ]);
    });
}

/*
| 外形監視が 5 分ごとに見る口（設計書 §9-6）。公開の組。
| 心拍が全部新しければ 200・古い物が 1 つでもあれば 503（どれが古いかは返さない）・DB に繋げなければ 503。
| web の組の middleware（セッション・CSRF・クッキー）を外す。監視の度にセッションを作らない。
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
})->withoutMiddleware('web');
