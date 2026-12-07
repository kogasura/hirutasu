<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\DailyLimitsRequest;
use App\Services\Kitchen\MenuService;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Http\RedirectResponse;

/**
 * 「明日」の画面から、品目ごとの 1 日の上限をまとめて保存する（設計書 §6-2 K-10・D-65・計画の L-6）。
 * 保存したら「明日」へ戻し、上限の form の下に知らせを出す（PRG）。
 */
final class TomorrowLimitsController extends Controller
{
    public function __invoke(DailyLimitsRequest $request, KitchenContext $context, MenuService $menu): RedirectResponse
    {
        $menu->saveDailyLimits($context->account(), $request->limits());

        return redirect()->route('kitchen.tomorrow')->with('notice', [
            'for' => 'limits',
            'text' => '保存しました',
            'undo' => null,
            'tone' => 'ok',
        ]);
    }
}
