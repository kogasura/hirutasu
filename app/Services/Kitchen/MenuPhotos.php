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
use App\Support\Kitchen\MenuPhotoCount;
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
        $file = $this->write($bytes);

        try {
            $oldKey = DB::transaction(function () use ($actor, $item, $file): ?string {
                // 店 → 品目 → 写真の順に握る（運営者が枠を変える側と同じ順・P-13）
                $kitchen = self::lockKitchen($actor);
                $locked = MenuItem::query()->lockForUpdate()->findOrFail($item->id);

                return $this->attach($actor, $kitchen, $locked, $file);
            });
        } catch (Throwable $e) {
            self::deleteFile($file['key']);

            throw $e;
        }

        if ($oldKey === null) {
            return false;
        }

        self::deleteFile($oldKey);

        return true;
    }

    /**
     * 写真を作り直して置き場に書く（トランザクションの外で呼ぶ・作り直しは遅いので行の鍵を持たない）。
     * 書いたファイルの publicKey と大きさを返す。後の attach が落ちたら、呼び手が deleteFile で消す。
     *
     * @return array{key: string, size: int}
     *
     * @throws ValidationException 写真を読めないとき
     */
    public function write(string $bytes): array
    {
        $jpeg = $this->reencoder->reencode($bytes)
            ?? throw ValidationException::withMessages(['photo' => self::UNREADABLE]);

        $key = Tokens::generate();
        self::store(self::path($key), $jpeg);

        return ['key' => $key, 'size' => strlen($jpeg)];
    }

    /**
     * 店の行を握る（写真の枠を数える前・トランザクションの中で、品目より先に握る・P-13）。
     */
    public static function lockKitchen(KitchenAccount $actor): Kitchen
    {
        return Kitchen::query()->lockForUpdate()->findOrFail($actor->kitchen_id);
    }

    /**
     * write で書いたファイルを品目の写真にする（行を書いて監査を 1 行）。前の写真の publicKey を返す（無ければ null）。
     * トランザクションの中で、店の行（lockKitchen）と品目の行を握った後に呼ぶ。前のファイルは、確定の後に呼び手が消す。
     *
     * @param  array{key: string, size: int}  $file
     *
     * @throws ValidationException 枠を越えるとき
     */
    public function attach(KitchenAccount $actor, Kitchen $kitchen, MenuItem $locked, array $file): ?string
    {
        $image = MenuItemImage::query()->where('menu_item_id', $locked->id)->lockForUpdate()->first();

        // 数えるのは消していない品目の写真（数え方は MenuPhotoCount の 1 か所）
        if ($image === null && MenuPhotoCount::of($kitchen->id) >= $kitchen->image_quota) {
            throw ValidationException::withMessages(['photo' => '写真は店ごとに '.$kitchen->image_quota.' 枚までです']);
        }

        $oldKey = $image?->public_key;
        $image ??= new MenuItemImage;
        // kitchen_id は BelongsToKitchen が文脈の店で入れる。止めた印（disabled_at）は替えても残す
        $image->forceFill([
            'menu_item_id' => $locked->id,
            'public_key' => $file['key'],
            'content_type' => self::CONTENT_TYPE,
            'byte_size' => $file['size'],
        ]);
        $image->save();

        $this->audit->write(ActorType::KitchenOwner, $actor->id, 'menu_item.photo_set', self::TARGET, $locked->id, [
            'detail' => ['byteSize' => $image->byte_size, 'replaced' => $oldKey !== null],
        ]);

        return $oldKey;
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

        self::deleteFile($key);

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
     * 写真のファイルと、一覧に出す小さい写真を消す（もう無くても落ちない）。トランザクションが確定した後に呼ぶ。
     */
    public static function deleteFile(string $publicKey): void
    {
        self::disk()->delete([self::path($publicKey), self::smallPath($publicKey)]);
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
     * 一覧に出す小さい写真の置き場。最初に配るときに MenuPhotoServer が作る（上げるときは作らない）。
     */
    public static function smallPath(string $publicKey): string
    {
        return self::DIR.'/small/'.$publicKey.'.jpg';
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
