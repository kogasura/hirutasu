<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Services\Kitchen\DayCounts;
use App\Services\Kitchen\DayProgress;
use App\Services\Kitchen\DaySites;
use App\Services\Kitchen\TomorrowItems;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

/**
 * 弁当屋の「今日」（設計書 §13-2・D-52）。下のナビの 1 番目で、ログインの後に開く画面。route は kitchen.home・/kitchen のまま。
 * 今日（JST）がお弁当の日かと、今日の締切・支払い済みの数（合計と品目ごと）を読むだけで出す（進み具合の操作は ProgressController）。
 * 品目ごとは明日と同じ TomorrowItems で組み、注文のある品目だけに絞る。お休みの日は数と品目ごとを出さない（画面の側）。
 * ただし払い済みの注文があれば、お休みの日でも出す。
 * その下に、配達先ごとの内訳（DaySites・注文があるときだけ）を出す。
 * 掲載中でない店は、今日に払い済みの注文があれば日と数に字を添えて出し、無ければ DayCounts::unlistedNotice の字だけを出す。
 * 始める前の店（DRAFT）は、上の帯で足りるので unlistedNotice の字を出さない。
 */
final class HomeController extends Controller
{
    public function __invoke(KitchenContext $context, DayCounts $counts): View
    {
        $kitchen = $context->kitchen();
        $account = $context->account();
        $now = CarbonImmutable::now('UTC');
        $today = $counts->today($kitchen, $now);
        $draft = $kitchen->status === KitchenStatus::Draft;

        // 暗号文の有無で見る（ここでは戻さない）
        $setupDone = ! JpText::isBlank($kitchen->name)
            && $account->owner_name_enc !== null
            && $account->owner_phone_enc !== null;

        return view('kitchen.home', [
            // 帯と同じ JpText::isBlank で決める（空白だけの名前は出さない）
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            'setupDone' => $setupDone,
            'startable' => $draft,
            'unlisted' => $today === null && ! $draft ? DayCounts::unlistedNotice($kitchen) : null,
            'today' => $today,
            // 注文のある品目だけ（消した品目も、注文があれば末尾に出る）。注文が無ければ引かない
            'items' => $today === null || $today['total'] === 0 ? [] : array_values(array_filter(
                TomorrowItems::of($kitchen, $today, $now),
                static fn (array $item): bool => $item['count'] >= 1,
            )),
            'sites' => $today === null ? [] : DaySites::of($today['date']),
            'progress' => $today === null ? null : DayProgress::of($today['date'], $now),
        ]);
    }
}
