<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\DailyMenuRequest;
use App\Services\Kitchen\DailyMenuBoard;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 日替わりの月表を出す・保存する（設計書 §6-2 K-6・D-41）。
 * 月は ?month=YYYY-MM（無ければ今月・JST）。今月から 12 か月先の外と、形の違う月は 404。
 * 店の文脈は要求ごとに作り直すので、constructor では受けず、メソッドで受ける。
 */
final class DailyMenuController extends Controller
{
    public function show(Request $request, KitchenContext $context, DailyMenuBoard $board): View
    {
        $month = $request->query('month') ?? DailyMenuBoard::thisMonth();

        if (! is_string($month) || ! DailyMenuBoard::isOpenMonth($month)) {
            abort(404);
        }

        return view('kitchen.daily', [
            'month' => $month,
            'shopName' => $context->kitchen()->name,
            ...$board->board($month),
        ]);
    }

    public function update(DailyMenuRequest $request, KitchenContext $context, DailyMenuBoard $board): RedirectResponse
    {
        $month = $request->month();
        ['changed' => $changed, 'skipped' => $skipped] = $board->saveMonth($context->account(), $month, $request->names());

        // 締切を過ぎた日の値（締切の前に開いた月表から送ったとき）は書かないので、黙らずに知らせる（D-51）
        [$text, $tone] = match (true) {
            $skipped > 0 => [($changed > 0 ? '保存しました。' : '').'締切を過ぎた日は保存しませんでした', 'alert'],
            $changed > 0 => ['保存しました', 'ok'],
            default => ['変えた所はありません', 'quiet'],
        };

        return redirect()->route('kitchen.daily', ['month' => $month])->with('notice', [
            // 月表の <x-action-form> の notice と同じ名前
            'for' => 'daily',
            'text' => $text,
            'undo' => null,
            'tone' => $tone,
        ]);
    }
}
