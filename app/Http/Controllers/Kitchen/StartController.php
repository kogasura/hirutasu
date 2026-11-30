<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Kitchen\ReadinessItem;
use App\Domain\Text\JpText;
use App\Http\Controllers\Controller;
use App\Services\Kitchen\KitchenLifecycle;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * お店を始める（設計書 §6-2 K-2・Q-21・見本 g-shop.html の「お店の準備」）。
 * そろえるものを並べ、そろえば押せる。開けるのは DRAFT の店だけで、始めた店はお店の画面へ戻す。
 * 始めても、作業員が注文できるのは運営者が QR を出した後（D-38）。
 */
final class StartController extends Controller
{
    public function show(KitchenContext $context, KitchenLifecycle $lifecycle): View|RedirectResponse
    {
        $kitchen = $context->kitchen();

        if ($kitchen->status !== KitchenStatus::Draft) {
            return redirect()->route('kitchen.shop');
        }

        $missing = $lifecycle->readiness($kitchen)->missing;
        $items = array_map(fn (ReadinessItem $item): array => [
            'label' => self::label($item),
            'url' => route($item === ReadinessItem::MenuItem ? 'kitchen.menu' : 'kitchen.shop'),
            'done' => ! in_array($item, $missing, true),
        ], ReadinessItem::cases());

        return view('kitchen.start', [
            'shopName' => JpText::isBlank($kitchen->name) ? null : $kitchen->name,
            'items' => $items,
            'doneCount' => count(ReadinessItem::cases()) - count($missing),
            'ready' => $missing === [],
        ]);
    }

    /**
     * 始めたら、お店の画面の「いまのお店」に知らせと「取り消す」（公開を外す・Q-44）を出す。
     * 押し直し（もう始めた店）はお店の画面へ「もう始めています」。そろわないときは、この画面へ戻す。
     */
    public function store(KitchenContext $context, KitchenLifecycle $lifecycle): RedirectResponse
    {
        return match ($lifecycle->start($context->account(), $context->kitchen())) {
            'started' => redirect()->route('kitchen.shop')->with('notice', [
                'for' => PublishController::NOTICE,
                'text' => 'お店を始めました',
                'undo' => route('kitchen.shop.unpublish'),
                'tone' => 'ok',
            ]),
            'already' => redirect()->route('kitchen.shop')->with('notice', [
                'for' => PublishController::NOTICE,
                'text' => 'もう始めています',
                'undo' => null,
                'tone' => 'quiet',
            ]),
            'not_ready' => redirect()->route('kitchen.start')->with('notice', [
                'for' => 'start',
                'text' => 'そろっていないので、まだ始められません',
                'undo' => null,
                'tone' => 'alert',
            ]),
        };
    }

    /**
     * そろえるものの字（画面の並びは ReadinessItem の宣言の順）。
     */
    private static function label(ReadinessItem $item): string
    {
        return match ($item) {
            ReadinessItem::Name => '店の名前',
            ReadinessItem::Phone => '電話',
            ReadinessItem::NotifyEmail => '発注の知らせの宛先',
            ReadinessItem::MenuItem => '弁当 1 品以上',
        };
    }
}
