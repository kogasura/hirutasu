<?php

declare(strict_types=1);

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| route を 3 つの組に分ける（設計書 §11-1）。組ごとに、フォルダのファイルを全部読む（名前の順）。
| 機能の PR は、組のフォルダに自分のファイルを 1 つ足す。この web.php は変えない。
| どの route も、名前の頭（public.・kitchen.・ops.）で組が分かる。網羅は tests/Guard/RouteCoverageTest.php で見る。
| web の middleware（セッション・CSRF・クッキー）は、bootstrap/app.php がこのファイルの全部の route に付ける。ここでは書かない。
|
| - 公開（public.）: routes/public/*.php。ログインを見ない。ファイルで決めるのは throttle（基本は throttle:anon_ip）と、
|   web を外すときの withoutMiddleware('web')（/health）だけ。
|   /kitchen/login などの入口は、URL が /kitchen/... でもこの組に置く。
| - オーナー（kitchen.・/kitchen）: routes/kitchen/*.php。ログインしたオーナーの店の文脈で動く。
| - 運営者（ops.・/ops）: routes/ops/*.php。ログインした運営者だけ。
*/

foreach (glob(__DIR__.'/public/*.php') ?: [] as $file) {
    Route::name('public.')->group($file);
}

foreach (glob(__DIR__.'/kitchen/*.php') ?: [] as $file) {
    Route::prefix('kitchen')
        ->name('kitchen.')
        ->middleware(['auth:kitchen', 'kitchen.context', 'throttle:user'])
        ->group($file);
}

foreach (glob(__DIR__.'/ops/*.php') ?: [] as $file) {
    Route::prefix('ops')
        ->name('ops.')
        ->middleware(['auth:operator', 'ops.login_version', 'throttle:user'])
        ->group($file);
}

/*
| 見本の部品の一覧（目で確かめる用）。手元（APP_ENV=local）のときだけ置く。本番とテストの route には無い。
| POST は部品の form の送り先。押した部品の知らせを flash に入れて戻す（PRG と「取り消す」を目で見る用）。
*/
if (app()->environment('local')) {
    Route::name('public.dev.')->group(function (): void {
        Route::view('/__ui', 'dev.ui')->name('ui');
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
        })->name('ui.send');
    });
}
