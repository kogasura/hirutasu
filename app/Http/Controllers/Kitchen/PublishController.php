<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\PublishToggleRequest;
use App\Services\Kitchen\KitchenLifecycle;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Http\RedirectResponse;

/**
 * 公開を出す・外す（設計書 §6-2 K-16・Q-44・見本の「お店を出す／休む」M-1）。お店の画面の <x-toggle-form> から送る。
 * 送られた published（切り替えた後の形）があれば、それで決める。無ければ口の形にする（「取り消す」は値を送らず逆の口へ POST する）。
 * 押し直しても同じ形になる。
 * 状態は変えない。出せるのは始めた後で止められていない店だけ。
 */
final class PublishController extends Controller
{
    /** お店の画面の「いまのお店」の知らせの名前（<x-toggle-form> の notice と同じ） */
    public const string NOTICE = 'shop-publish';

    public function publish(PublishToggleRequest $request, KitchenContext $context, KitchenLifecycle $lifecycle): RedirectResponse
    {
        return $request->publishes(true) ? self::toPublished($context, $lifecycle) : self::toUnpublished($context, $lifecycle);
    }

    public function unpublish(PublishToggleRequest $request, KitchenContext $context, KitchenLifecycle $lifecycle): RedirectResponse
    {
        return $request->publishes(false) ? self::toPublished($context, $lifecycle) : self::toUnpublished($context, $lifecycle);
    }

    private static function toPublished(KitchenContext $context, KitchenLifecycle $lifecycle): RedirectResponse
    {
        $outcome = $lifecycle->publish($context->account(), $context->kitchen());

        return match ($outcome) {
            'changed' => self::back('お店を出しました', route('kitchen.shop.unpublish'), 'ok'),
            'unchanged' => self::back('もう出してあります', null, 'ok'),
            'not_started', 'suspended' => self::refused($outcome),
        };
    }

    private static function toUnpublished(KitchenContext $context, KitchenLifecycle $lifecycle): RedirectResponse
    {
        $outcome = $lifecycle->unpublish($context->account(), $context->kitchen());

        return match ($outcome) {
            'changed' => self::back('お店を休みにしました', route('kitchen.shop.publish'), 'quiet'),
            'unchanged' => self::back('もう休みにしてあります', null, 'quiet'),
            'not_started', 'suspended' => self::refused($outcome),
        };
    }

    /**
     * 出せない店（始める前・止められている）。古いタブから送ったときなど。訳はサービスがロックした行で決める。
     *
     * @param  'not_started'|'suspended'  $reason
     */
    private static function refused(string $reason): RedirectResponse
    {
        $text = match ($reason) {
            'not_started' => 'お店を始めてから出せます',
            'suspended' => '止められているので出せません',
        };

        return self::back($text, null, 'alert');
    }

    /**
     * @param  'ok'|'quiet'|'alert'  $tone
     */
    private static function back(string $text, ?string $undo, string $tone): RedirectResponse
    {
        return redirect()->route('kitchen.shop')->with('notice', [
            'for' => self::NOTICE,
            'text' => $text,
            'undo' => $undo,
            'tone' => $tone,
        ]);
    }
}
