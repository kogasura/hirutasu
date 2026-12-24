<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use App\Support\Database\UnscopedAccess;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * チラシ（A4）に載せる「メニュー例」。その店の、休んでいない弁当を並び順の上から 3 つ（注文の画面と同じ並び・GuestMenu::items）。
 * 値段は載せない（刷った後に変わる）。写真は注文の画面と同じ公開の URL（大きい方）。写真が無ければ名前だけ。
 * 運営者の画面から引くので、店の文脈は無い。店の id を渡して絞る。
 */
#[UnscopedAccess(reason: '運営者の画面（店の文脈が無い）から、QR の店の弁当だけを kitchen_id で絞って引く')]
final class FlyerMenu
{
    public const int COUNT = 3;

    /**
     * @return list<array{name: string, photoUrl: string|null}>
     */
    public static function examples(Kitchen $kitchen): array
    {
        return array_values(MenuItem::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchen->id)
            ->where('is_resting', false)
            ->with(['image' => fn (HasOne $query): HasOne => $query->withoutGlobalScope(KitchenScope::class)->whereNull('disabled_at')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(self::COUNT)
            ->get()
            ->map(static fn (MenuItem $item): array => [
                'name' => $item->name,
                'photoUrl' => $item->image !== null ? route('public.photo', ['token' => $item->image->public_key]) : null,
            ])
            ->all());
    }
}
