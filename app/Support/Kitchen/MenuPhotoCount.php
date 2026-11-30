<?php

declare(strict_types=1);

namespace App\Support\Kitchen;

use App\Models\MenuItemImage;
use App\Models\Scopes\KitchenScope;
use App\Support\Database\UnscopedAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * 店の写真の数を数える 1 か所（設計書 §6-2 K-7・§6-1 O-21・Q-25・P-13）。枠（kitchens.image_quota）と比べる数。
 * 写真を足す側（MenuPhotos::set）も、運営者が枠を変える側（KitchenCompliance）も、これで数える。
 * 数えるのは消していない品目の写真（止めた写真も品目に残るので数える）。
 * 消した品目の写真は、品目を消すときにファイルを消す（MenuService::delete）ので、数えなくても置き場は増えない。
 * 運営者は店の文脈の外で数えるので、scope を外して店の id で絞る。
 */
#[UnscopedAccess(reason: '店の写真の数を、店の文脈の外でも店の id で絞って数える')]
final class MenuPhotoCount
{
    public static function of(int $kitchenId): int
    {
        return MenuItemImage::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchenId)
            // 消した品目（soft delete）の写真は数えない
            ->whereHas('menuItem', fn (Builder $query): Builder => $query->withoutGlobalScope(KitchenScope::class))
            ->count();
    }
}
