<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItemImage;
use App\Models\Scopes\KitchenScope;
use App\Support\Database\UnscopedAccess;
use App\Support\Images\JpegReencoder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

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

    public function __construct(private readonly JpegReencoder $reencoder) {}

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
        return $this->isServable($publicKey) ? self::read(MenuPhotos::path($publicKey)) : null;
    }

    /**
     * 一覧に出す小さい写真の中身。配ってよいかは servable と同じ見方。
     * まだ無ければ、もとの写真から作って置く（前からある写真も、最初に開かれたときにできる）。
     * 作れなければもとの写真を返す。置けなくても、作った写真は返す。
     */
    public function servableSmall(string $publicKey): ?string
    {
        if (! $this->isServable($publicKey)) {
            return null;
        }

        $small = self::read(MenuPhotos::smallPath($publicKey));

        if ($small !== null) {
            return $small;
        }

        $original = self::read(MenuPhotos::path($publicKey));

        if ($original === null) {
            return null;
        }

        $small = $this->reencoder->small($original);

        if ($small === null) {
            return $original;
        }

        try {
            $this->storeSmall($publicKey, $small);
        } catch (Throwable $e) {
            // フォルダを作れないときの例外は disk の throw => false でも外へ出る。写真は返す
            report($e);
        }

        return $small;
    }

    /**
     * 同じ写真を同時に作っても混ざらないよう、一時のファイルの名前は毎回替える。
     * 作っている間に写真が消されていたら、置いた物を消す（消す口の無いファイルを残さない）。
     */
    private function storeSmall(string $publicKey, string $small): void
    {
        $path = MenuPhotos::smallPath($publicKey);
        $tmp = $path.'.'.Str::random(8).'.tmp';

        if (MenuPhotos::disk()->put($tmp, $small) && ! MenuPhotos::disk()->move($tmp, $path)) {
            MenuPhotos::disk()->delete($tmp);
        }

        if (! MenuPhotos::disk()->exists(MenuPhotos::path($publicKey))) {
            MenuPhotos::disk()->delete($path);
        }
    }

    /**
     * その publicKey の写真を配ってよいか。
     */
    private function isServable(string $publicKey): bool
    {
        return MenuItemImage::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('public_key', $publicKey)
            ->whereNull('disabled_at')
            // 消した品目（soft delete）の写真は配らない
            ->whereHas('menuItem', fn (Builder $query): Builder => $query->withoutGlobalScope(KitchenScope::class))
            ->whereIn('kitchen_id', Kitchen::query()->select('id')->whereIn('status', self::SERVED_STATUSES))
            ->exists();
    }

    private static function read(string $path): ?string
    {
        $jpeg = MenuPhotos::disk()->get($path);

        return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
    }
}
