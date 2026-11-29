<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Contracts\HasStateColumns;
use App\Models\StateGuardedBuilder;
use App\Support\StateWrites;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * 状態の列を、StateWrites::run の外で保存させない（設計書 §11-2 の 7）。
 * $kitchen->status = …; save()・forceFill・新しく作る行も、saving で止める。
 * delete（soft delete も物理削除も）と increment・decrement は、モデルの値を書き換える前に止める。
 * 断った後に、手元のモデルへ書きかけの値を残さないため。*Quietly（event を通らない）も止まる。
 * 一括の書き換えは saving を通らないので、StateGuardedBuilder で止める。
 *
 * @phpstan-require-implements HasStateColumns
 *
 * @phpstan-require-extends Model
 */
trait GuardsStateColumns
{
    /**
     * soft delete も deleted_at を書くので断る。forceDelete・deleteQuietly もここを通る。
     *
     * @return bool|null
     */
    public function delete()
    {
        if (! StateWrites::active()) {
            // SoftDeletes の forceDelete は、印を立ててから delete を呼ぶ。断るときは印を戻す
            // （戻さないと、次の delete が物理削除になる）
            if (property_exists($this, 'forceDeleting')) {
                $this->forceDeleting = false;
            }

            throw StateGuardedBuilder::refusal($this, 'delete');
        }

        return parent::delete();
    }

    protected static function bootGuardsStateColumns(): void
    {
        static::saving(static function (Model&HasStateColumns $model): void {
            if (StateWrites::active()) {
                return;
            }

            $dirty = array_values(array_intersect($model->stateColumns(), array_keys($model->getDirty())));

            if ($dirty !== []) {
                throw new LogicException('状態の列（'.implode('・', $dirty).'）は、決まった所でしか書き換えられません。');
            }
        });
    }

    /**
     * increment・decrement（*Quietly を含む）。本体は値を足してから保存するので、その前に断る。
     *
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     * @param  string  $method
     * @return int|false
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        $this->assertStateWritable($method);

        return parent::incrementOrDecrement($column, $amount, $extra, $method);
    }

    /**
     * incrementEach・decrementEach（*Quietly を含む）。理由は incrementOrDecrement と同じ。
     *
     * @param  array<string, float|int>  $columns
     * @param  array<string, mixed>  $extra
     * @return int|false
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        $this->assertStateWritable($method);

        return parent::incrementOrDecrementEach($columns, $extra, $method);
    }

    private function assertStateWritable(string $method): void
    {
        if (! StateWrites::active()) {
            throw StateGuardedBuilder::refusal($this, $method);
        }
    }
}
