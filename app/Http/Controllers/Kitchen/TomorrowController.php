<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Services\Kitchen\DayCounts;
use App\Support\Kitchen\KitchenContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

/**
 * 弁当屋の「明日」（設計書 §13-2・K-10・D-52）。下のナビの 2 番目。
 * 次のお弁当の日（今日より後の最初のお弁当の日。締切の後も出す）と、その日の締切・受付終了・支払い済みの数を読むだけで出す。
 * 掲載中でない店は、払い済みの注文がある最初の日を字を添えて出し、無ければ DayCounts::unlistedNotice の字だけを出す。
 * 「この数で作ります」などの操作は M4 で足す。
 */
final class TomorrowController extends Controller
{
    public function __invoke(KitchenContext $context, DayCounts $counts): View
    {
        $kitchen = $context->kitchen();
        $unlisted = DayCounts::unlistedNotice($kitchen);
        $day = $counts->next($kitchen, CarbonImmutable::now('UTC'));

        return view('kitchen.tomorrow', [
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            // 掲載中なら $unlisted は null（日が無ければ「まだありません」）
            'unlisted' => $day === null ? $unlisted : null,
            'day' => $day,
        ]);
    }
}
