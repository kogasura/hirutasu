<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Contracts\HasStateColumns;
use App\Support\StateWrites;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * 状態の列を、StateWrites::run の外で保存させない（設計書 §11-2 の 7）。
 * $kitchen->status = …; save()・forceFill・新しく作る行も、saving で止める。
 * 一括の書き換えは saving を通らないので、StateGuardedBuilder で止める。
 *
 * @phpstan-require-implements HasStateColumns
 */
trait GuardsStateColumns
{
    protected static function bootGuardsStateColumns(): void
    {
        static::saving(static function (Model&HasStateColumns $model): void {
            if (StateWrites::active()) {
                return;
            }

            $dirty = array_values(array_filter(
                $model->stateColumns(),
                static fn (string $column): bool => $model->isDirty($column),
            ));

            if ($dirty !== []) {
                throw new LogicException('状態の列（'.implode('・', $dirty).'）は、決まった所でしか書き換えられません。');
            }
        });
    }
}
