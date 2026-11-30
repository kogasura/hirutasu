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
            'url' => self::url($item),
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
        return match ($lifecycle->submit($context->account(), $context->kitchen())) {
            'started' => self::notice('kitchen.shop', PublishController::NOTICE, 'お店を始めました', route('kitchen.shop.unpublish'), 'ok'),
            'already' => self::notice('kitchen.shop', PublishController::NOTICE, 'もう始めています', null, 'quiet'),
            'not_ready' => self::notice('kitchen.start', 'start', 'そろっていないので、まだ始められません', null, 'alert'),
        };
    }

    /**
     * @param  'ok'|'quiet'|'alert'  $tone
     */
    private static function notice(string $route, string $for, string $text, ?string $undo, string $tone): RedirectResponse
    {
        return redirect()->route($route)->with('notice', [
            'for' => $for,
            'text' => $text,
            'undo' => $undo,
            'tone' => $tone,
        ]);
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

    /**
     * そろえるものを直す画面。
     */
    private static function url(ReadinessItem $item): string
    {
        return match ($item) {
            ReadinessItem::Name, ReadinessItem::Phone, ReadinessItem::NotifyEmail => route('kitchen.shop'),
            ReadinessItem::MenuItem => route('kitchen.menu'),
        };
    }
}
