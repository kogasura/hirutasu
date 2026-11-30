<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;

/**
 * オーナーのホーム（設計書 §13-2・K-10・K-15・D-41）。
 * 次のお弁当の日と月の個数は、お弁当の日と注文ができるまで空の形で出す。
 */
final class HomeController extends Controller
{
    public function __invoke(KitchenContext $context): View
    {
        $kitchen = $context->kitchen();
        $account = $context->account();

        // 暗号文の有無で見る（ここでは戻さない）
        $setupDone = ! JpText::isBlank($kitchen->name)
            && $account->owner_name_enc !== null
            && $account->owner_phone_enc !== null;

        return view('kitchen.home', [
            // 帯と同じ JpText::isBlank で決める（空白だけの名前は出さない）
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            'setupDone' => $setupDone,
            'startable' => $kitchen->status === KitchenStatus::Draft,
        ]);
    }
}
