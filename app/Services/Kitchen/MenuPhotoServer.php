<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItemImage;
use App\Models\Scopes\KitchenScope;
use App\Support\Database\UnscopedAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * 品目の写真を配る（設計書 §9-9・P-12）。店の文脈を張らずに、publicKey だけで引く 1 か所。
 * scope を外してよいのはこのクラスだけ（上げる・替える・消すは MenuPhotos が店の文脈の中で行う）。
 * ファイルの置き場は MenuPhotos と共にする（MenuPhotos::path・MenuPhotos::disk）。
 */
#[UnscopedAccess(reason: '写真の配信は店の文脈を張らず、publicKey だけで引く 1 か所（P-12）')]
final class MenuPhotoServer
{
    /**
     * 配ってよい店の状態。始める前の店（DRAFT）も自分の写真を見られる。止めた店（SUSPENDED）と差し戻しは配らない（P-12）。
     * 消した店は SoftDeletes の scope で外れる。
     */
    private const array SERVED_STATUSES = [KitchenStatus::Draft, KitchenStatus::PendingReview, KitchenStatus::Approved];

    /**
     * この状態の店の写真を配るか（オーナーの弁当を直す画面も、配らない店では写真を出さない）。
     */
    public static function serves(KitchenStatus $status): bool
    {
        return in_array($status, self::SERVED_STATUSES, true);
    }

    /**
     * 配ってよい写真の中身（JPEG）。無い・止めた写真・消した品目・止めた店・消した店は、どれも null（同じ 404 にする）。
     */
    public function servable(string $publicKey): ?string
    {
        $image = MenuItemImage::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('public_key', $publicKey)
            ->whereNull('disabled_at')
            // 消した品目（soft delete）の写真は配らない
            ->whereHas('menuItem', fn (Builder $query): Builder => $query->withoutGlobalScope(KitchenScope::class))
            ->whereIn('kitchen_id', Kitchen::query()->select('id')->whereIn('status', self::SERVED_STATUSES))
            ->first();

        if ($image === null) {
            return null;
        }

        $jpeg = MenuPhotos::disk()->get(MenuPhotos::path($image->public_key));

        return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
    }
}
