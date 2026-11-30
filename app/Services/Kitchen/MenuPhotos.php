<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Services\Audit\AuditLogger;
use App\Support\Crypto\Tokens;
use App\Support\Images\JpegReencoder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * 品目の写真を上げる・替える・消す（設計書 §6-2 K-7・§9-9・Q-25・P-13）。配るのは MenuPhotoServer（P-12）。
 * 中身は storage/app/private/menu/<publicKey>.jpg に置く（公開のフォルダの外・配信のコントローラを通す）。
 * 書くときは一時のファイルに書いてから名前を付け替える（半端なファイルを配らない）。
 * 替えるたびに publicKey を作り直す（古い URL はすぐ 404 になり、ブラウザに残った古い写真も使われない）。
 * 古いファイルを消すのは、行を書いたトランザクションが確定した後（戻ったときに古い写真を失わない）。
 *
 * 店の文脈の中で呼ぶ（品目と写真は BelongsToKitchen の scope で文脈の店の物だけ）。
 * 枠（kitchens.image_quota）は店の行を握ってから数える（運営者が枠を変える側も店の行を握る・P-13）。
 * 運営が止めた写真（disabled_at）は、品目の単位で止めた印を残す（Q-25）。替えても消しても印は外れない。
 */
final class MenuPhotos
{
    /** 読めない写真の断り（入力の検査で寸法を読めないときも同じ字） */
    public const string UNREADABLE = '写真を読めませんでした。別の写真を選んでください';

    private const string TARGET = 'menu_item';

    private const string CONTENT_TYPE = 'image/jpeg';

    /** 置き場（local の disk の中） */
    private const string DIR = 'menu';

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

                // 数えるのは文脈の店の、消していない品目の写真（止めた写真も品目に残るので数える）。
                // 消した品目の写真は、品目を消すときにファイルを消す（MenuService::delete）ので、数えなくても置き場は増えない
                if ($image === null && MenuItemImage::query()->whereHas('menuItem')->count() >= $kitchen->image_quota) {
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
     * 運営が止めた写真は、行を残してファイルだけを消す（止めた印を残し、上げ直しても配らない・Q-25）。
     */
    public function remove(KitchenAccount $actor, MenuItem $item): bool
    {
        $key = DB::transaction(function () use ($actor, $item): ?string {
            $locked = MenuItem::query()->lockForUpdate()->findOrFail($item->id);
            $image = MenuItemImage::query()->where('menu_item_id', $locked->id)->lockForUpdate()->first();

            // 止めた写真でファイルをもう消してあれば、何もしない
            if ($image === null || ($image->disabled_at !== null && ! self::stored($image))) {
                return null;
            }

            $key = $image->public_key;

            if ($image->disabled_at === null) {
                $image->delete();
            }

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
     * 品目を消すトランザクションの中で、その品目の写真の行を片付ける（品目の行を握った後に呼ぶ）。
     * 写真があれば publicKey を返す。ファイルは、確定の後に deleteFile で消す（戻ったときに写真を失わない）。
     * 運営が止めた写真は、remove と同じく行を残す（止めた印を残す・Q-25）。消した品目の写真は枠に数えない（P-13）。
     */
    public static function detachFromDeletedItem(MenuItem $locked): ?string
    {
        $image = MenuItemImage::query()->where('menu_item_id', $locked->id)->lockForUpdate()->first();

        if ($image === null) {
            return null;
        }

        if ($image->disabled_at === null) {
            $image->delete();
        }

        return $image->public_key;
    }

    /**
     * 写真のファイルを消す（もう無くても落ちない）。トランザクションが確定した後に呼ぶ。
     */
    public static function deleteFile(string $publicKey): void
    {
        self::disk()->delete(self::path($publicKey));
    }

    /**
     * 行の写真のファイルがあるか（止めた写真を消した後は、行だけが残る）。
     */
    public static function stored(MenuItemImage $image): bool
    {
        return self::disk()->exists(self::path($image->public_key));
    }

    /**
     * 写真のファイルの置き場（MenuPhotoServer と共にする）。
     */
    public static function path(string $publicKey): string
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

    /**
     * 写真を置く disk（MenuPhotoServer と共にする）。
     */
    public static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
