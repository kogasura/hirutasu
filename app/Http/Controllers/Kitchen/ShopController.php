<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ShopRequest;
use App\Services\Kitchen\ShopProfile;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * お店（設計書 §13-2・§6-2 K-3・K-9）。お店の情報と営業する曜日。
 * いまのお店（状態・公開・公開の切り替え）と運営の連絡先は D-62 で外した。始める入口は今日の画面の帯（/kitchen/start）。
 */
final class ShopController extends Controller
{
    public function show(KitchenContext $context): View
    {
        $kitchen = $context->kitchen();
        $weekdays = BusinessWeekdays::fromBits($kitchen->business_weekdays);

        return view('kitchen.shop', [
            'kitchen' => $kitchen,
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            'openDays' => array_values(array_filter(range(1, 7), $weekdays->has(...))),
        ]);
    }

    public function update(ShopRequest $request, KitchenContext $context, ShopProfile $profile): RedirectResponse
    {
        $profile->save($context->kitchen(), $context->account(), $request->profile());

        return redirect()->route('kitchen.shop')->with('notice', [
            'for' => 'shop',
            'text' => '保存しました',
            'undo' => null,
            'tone' => 'ok',
        ]);
    }
}
