<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Scopes\KitchenScope;
use App\Services\Audit\AuditLogger;
use App\Support\Crypto\Tokens;
use App\Support\Database\UnscopedAccess;
use App\Support\Images\JpegReencoder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * 品目の写真を上げる・替える・消す・配る（設計書 §6-2 K-7・§9-9・Q-25・P-12・P-13）。
 * 中身は storage/app/private/menu/<publicKey>.jpg に置く（公開のフォルダの外・配信のコントローラを通す）。
 * 書くときは一時のファイルに書いてから名前を付け替える（半端なファイルを配らない）。
 * 替えるたびに publicKey を作り直す（古い URL はすぐ 404 になり、ブラウザに残った古い写真も使われない）。
 * 古いファイルを消すのは、行を書いたトランザクションが確定した後（戻ったときに古い写真を失わない）。
 *
 * 上げる・替える・消すは店の文脈の中で呼ぶ（品目と写真は BelongsToKitchen の scope で文脈の店の物だけ）。
 * 枠（kitchens.image_quota）は店の行を握ってから数える（運営者が枠を変える側も店の行を握る・P-13）。
 * 配る（servable）だけは店の文脈の外で、publicKey だけで引く 1 か所（P-12）。
 */
#[UnscopedAccess(reason: '写真の配信は店の文脈を張らず、publicKey だけで引く 1 か所（P-12）')]
final class MenuPhotos
{
    /** 読めない写真の断り（入力の検査で寸法を読めないときも同じ字） */
    public const string UNREADABLE = '写真を読めませんでした。別の写真を選んでください';

    private const string TARGET = 'menu_item';

    private const string CONTENT_TYPE = 'image/jpeg';

    /** 置き場（local の disk の中） */
    private const string DIR = 'menu';

    /**
     * 配ってよい店の状態。始める前の店（DRAFT）も自分の写真を見られる。止めた店（SUSPENDED）と差し戻しは配らない（P-12）。
     * 消した店は SoftDeletes の scope で外れる。
     */
    private const array SERVED_STATUSES = [KitchenStatus::Draft, KitchenStatus::PendingReview, KitchenStatus::Approved];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly JpegReencoder $reencoder,
    ) {}

    /**
     * 写真を上げる（無ければ）か替える（あれば）。替えたら true。
     *
     * @throws ValidationException 写真を読めないとき・枠を越えるとき
     */
    public function set(KitchenAccount $actor, MenuItem $item, string $bytes): bool
    {
        $jpeg = $this->reencoder->reencode($bytes)
            ?? throw ValidationException::withMessages(['photo' => self::UNREADABLE]);

        $key = Tokens::generate();
        $path = self::path($key);
        self::store($path, $jpeg);

        try {
            $oldKey = DB::transaction(function () use ($actor, $item, $key, $jpeg): ?string {
                // 店 → 品目 → 写真の順に握る（運営者が枠を変える側と同じ順・P-13）
                $kitchen = Kitchen::query()->lockForUpdate()->findOrFail($actor->kitchen_id);
                $locked = MenuItem::query()->lockForUpdate()->findOrFail($item->id);
                $image = MenuItemImage::query()->where('menu_item_id', $locked->id)->lockForUpdate()->first();

                // 数えるのは文脈の店の写真の全部（消した品目の写真もファイルを持つので数える）
                if ($image === null && MenuItemImage::query()->count() >= $kitchen->image_quota) {
                    throw ValidationException::withMessages(['photo' => '写真は店ごとに '.$kitchen->image_quota.' 枚までです']);
                }

                $oldKey = $image?->public_key;
                $image ??= new MenuItemImage;
                // kitchen_id は BelongsToKitchen が文脈の店で入れる。止めた印（disabled_at）は替えても残す
                $image->forceFill([
                    'menu_item_id' => $locked->id,
                    'public_key' => $key,
                    'content_type' => self::CONTENT_TYPE,
                    'byte_size' => strlen($jpeg),
                ]);
                $image->save();

                $this->audit->write(ActorType::KitchenOwner, $actor->id, 'menu_item.photo_set', self::TARGET, $locked->id, [
                    'detail' => ['byteSize' => $image->byte_size, 'replaced' => $oldKey !== null],
                ]);

                return $oldKey;
            });
        } catch (Throwable $e) {
            self::disk()->delete($path);

            throw $e;
        }

        if ($oldKey === null) {
            return false;
        }

        self::disk()->delete(self::path($oldKey));

        return true;
    }

    /**
     * 写真を消す（行とファイル）。消したら true、もう無ければ何も書かずに false。
     */
    public function remove(KitchenAccount $actor, MenuItem $item): bool
    {
        $key = DB::transaction(function () use ($actor, $item): ?string {
            $locked = MenuItem::query()->lockForUpdate()->findOrFail($item->id);
            $image = MenuItemImage::query()->where('menu_item_id', $locked->id)->lockForUpdate()->first();

            if ($image === null) {
                return null;
            }

            $key = $image->public_key;
            $image->delete();

            $this->audit->write(ActorType::KitchenOwner, $actor->id, 'menu_item.photo_removed', self::TARGET, $locked->id);

            return $key;
        });

        if ($key === null) {
            return false;
        }

        self::disk()->delete(self::path($key));

        return true;
    }

    /**
     * 配ってよい写真の中身（JPEG）。無い・止めた写真・消した品目・止めた店・消した店は、どれも null（同じ 404 にする）。
     * 店の文脈を張らずに、publicKey だけで引く（P-12）。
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

        $jpeg = self::disk()->get(self::path($image->public_key));

        return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
    }

    private static function path(string $publicKey): string
    {
        return self::DIR.'/'.$publicKey.'.jpg';
    }

    /**
     * 一時のファイルに書いてから名前を付け替える（local の disk の move は rename）。
     */
    private static function store(string $path, string $jpeg): void
    {
        $tmp = $path.'.tmp';

        if (! self::disk()->put($tmp, $jpeg)) {
            throw new RuntimeException('写真のファイルを書けませんでした。');
        }

        if (! self::disk()->move($tmp, $path)) {
            self::disk()->delete($tmp);

            throw new RuntimeException('写真のファイルの名前を付け替えられませんでした。');
        }
    }

    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
