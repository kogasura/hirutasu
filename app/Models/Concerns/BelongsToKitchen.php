<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Scopes\KitchenScope;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * 店の持ち物のモデル（kitchen_id を持つ表）に付ける（設計書 §11-2 の 1）。
 * 読むときは文脈の店の行だけに絞る（KitchenScope）。
 * 作るときは、文脈があれば kitchen_id を入れる。違う店の id なら断る。
 * 文脈が無いときは kitchen_id を渡さないと断る。
 * KitchenAccount には付けない（文脈はその行から引くため）。
 *
 * @phpstan-require-extends Model
 */
trait BelongsToKitchen // @phpstan-ignore trait.unused (まだどのモデルも使っていない。最初に使うモデルの PR でこの印を消す。消し忘れは PHPStan が知らせる)
{
    public static function bootBelongsToKitchen(): void
    {
        static::addGlobalScope(new KitchenScope);

        static::creating(static function (Model $model): void {
            $context = app(KitchenContext::class);
            // cast を通さない生の値で比べる（integer の cast は '12x' を 12 に変えてしまう）
            $given = $model->getAttributes()['kitchen_id'] ?? null;

            if (! $context->has()) {
                if ($given === null) {
                    throw new LogicException('店の文脈が無いので、kitchen_id を渡してください。');
                }

                return;
            }

            if ($given === null) {
                $model->setAttribute('kitchen_id', $context->id());

                return;
            }

            if (! self::sameKitchenId($given, $context->id())) {
                throw new LogicException('文脈と違う店の行は作れません。');
            }
        });
    }

    /**
     * 渡された kitchen_id（cast の前の生の値）が文脈の店の id と同じか。整数か数字だけの文字列のときだけ比べる。
     */
    private static function sameKitchenId(mixed $given, int $id): bool
    {
        if (is_string($given) && ctype_digit($given)) {
            $given = (int) $given;
        }

        return $given === $id;
    }
}
