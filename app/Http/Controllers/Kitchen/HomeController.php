<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Services\Kitchen\DayCounts;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

/**
 * 弁当屋の「今日」（設計書 §13-2・K-15・D-52）。下のナビの 1 番目で、ログインの後に開く画面。route は kitchen.home・/kitchen のまま。
 * 今日（JST）がお弁当の日かと、今日の支払い済みの数を読むだけで出す（作る作業の画面への入口は M4）。月の個数は注文ができるまで空の形。
 * 掲載中でない店には、今日のお弁当の日と数を出さず DayCounts::unlistedNotice の字を出す。
 */
final class HomeController extends Controller
{
    public function __invoke(KitchenContext $context, DayCounts $counts): View
    {
        $kitchen = $context->kitchen();
        $account = $context->account();
        $unlisted = DayCounts::unlistedNotice($kitchen);

        // 暗号文の有無で見る（ここでは戻さない）
        $setupDone = ! JpText::isBlank($kitchen->name)
            && $account->owner_name_enc !== null
            && $account->owner_phone_enc !== null;

        return view('kitchen.home', [
            // 帯と同じ JpText::isBlank で決める（空白だけの名前は出さない）
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            'setupDone' => $setupDone,
            'startable' => $kitchen->status === KitchenStatus::Draft,
            'unlisted' => $unlisted,
            'today' => $unlisted === null ? $counts->today($kitchen, CarbonImmutable::now('UTC')) : null,
        ]);
    }
}
