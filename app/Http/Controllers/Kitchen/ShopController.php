<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ShopRequest;
use App\Services\Kitchen\ShopProfile;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * お店（設計書 §13-2・§6-2 K-3・K-9）。お店の情報・営業する曜日・いまのお店・運営の連絡先。
 * いまのお店は読むだけ（公開を出す／外す・お店を始めるは後の PR）。
 */
final class ShopController extends Controller
{
    public function show(KitchenContext $context): View
    {
        $kitchen = $context->kitchen();
        $weekdays = BusinessWeekdays::fromBits($kitchen->business_weekdays);
        $contact = config('hirutasu.operator_notify_email');

        return view('kitchen.shop', [
            'kitchen' => $kitchen,
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            'openDays' => array_values(array_filter(range(1, 7), $weekdays->has(...))),
            'statusLabel' => self::statusLabel($kitchen->status),
            'statusClass' => self::statusClass($kitchen->status),
            'published' => $kitchen->status === KitchenStatus::Approved && $kitchen->published_at !== null,
            // 運営の連絡先。入っていなければ出さない
            'operatorEmail' => is_string($contact) && $contact !== '' ? $contact : null,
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

    /**
     * 店の状態の字（オーナーから見た字）。
     */
    private static function statusLabel(KitchenStatus $status): string
    {
        return match ($status) {
            KitchenStatus::Draft => '準備中',
            KitchenStatus::PendingReview => '確認待ち',
            KitchenStatus::Approved => '始めています',
            KitchenStatus::Rejected => '差し戻し',
            KitchenStatus::Suspended => '止められています',
        };
    }

    /**
     * 状態の点の形（設計書 §13-3）。まだ＝白抜き・始めている＝緑・止められている／差し戻し＝赤い四角。
     */
    private static function statusClass(KitchenStatus $status): string
    {
        return match ($status) {
            KitchenStatus::Draft, KitchenStatus::PendingReview => 'state--open',
            KitchenStatus::Approved => 'state--done',
            KitchenStatus::Suspended, KitchenStatus::Rejected => 'state--alert',
        };
    }
}
