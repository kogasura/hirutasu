<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\WeekdaysRequest;
use App\Services\Kitchen\ShopProfile;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * 毎週の休み（設計書 §6-2 K-9・§13-2・D-63）。休む曜日を選んで保存する（kitchens.business_weekdays に書く）。
 * 曜日を休みにしても、その曜日の PAID か PENDING の注文がある日は受付を続ける（D-45）。日ごとの例外の行は触らない（D-63）。
 */
final class WeekdayController extends Controller
{
    public function edit(KitchenContext $context): View
    {
        $kitchen = $context->kitchen();
        $weekdays = BusinessWeekdays::fromBits($kitchen->business_weekdays);

        return view('kitchen.weekdays', [
            'closedDays' => array_values(array_filter(range(1, 7), static fn (int $day): bool => ! $weekdays->has($day))),
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
        ]);
    }

    public function update(WeekdaysRequest $request, KitchenContext $context, ShopProfile $profile): RedirectResponse
    {
        $profile->saveWeekdays($context->kitchen(), $context->account(), $request->businessWeekdays());

        return redirect()->route('kitchen.shop.weekdays')->with('notice', [
            'for' => 'weekdays',
            'text' => '保存しました',
            'undo' => null,
            'tone' => 'ok',
        ]);
    }
}
