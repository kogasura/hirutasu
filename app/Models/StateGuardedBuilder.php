<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Contracts\HasStateColumns;
use App\Support\StateWrites;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * 状態の列を持つモデル（HasStateColumns）のクエリビルダー（設計書 §11-2 の 7）。
 * 一括の書き換えは saving を通らないので、ここで StateWrites::run の外なら止める。
 * update は渡した列に状態の列があるときだけ止める（モデルの save もここを通るため）。
 * upsert・increment・decrement・touch・updateOrInsert は、列によらず止める。
 * soft delete の delete・restore も update を通るので、deleted_at を守る。
 * 書く所を静的に固めるのは Larastan のルール（StateColumnBulkWriteRule）。ここは走る時の守り。
 *
 * @template TModel of Model&HasStateColumns
 *
 * @extends Builder<TModel>
 */
final class StateGuardedBuilder extends Builder
{
    /**
     * @param  array<mixed>  $values
     */
    public function update(array $values): int
    {
        if (! StateWrites::active()) {
            $state = array_map(strtolower(...), $this->model->stateColumns());

            foreach (array_keys($values) as $key) {
                if (in_array(self::columnName((string) $key), $state, true)) {
                    throw $this->blocked('update');
                }
            }
        }

        return parent::update($values);
    }

    /**
     * @param  array<model-property<TModel>, scalar|object|null>|array<int, array<model-property<TModel>, mixed>>  $values
     * @param  model-property<TModel>|array<int, model-property<TModel>>  $uniqueBy
     * @param  array<int|model-property<TModel>, mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        $this->assertActive('upsert');

        return parent::upsert($values, $uniqueBy, $update);
    }

    /**
     * @param  Expression|string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): int
    {
        $this->assertActive('increment');

        return parent::increment($column, $amount, $extra);
    }

    /**
     * @param  Expression|string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): int
    {
        $this->assertActive('decrement');

        return parent::decrement($column, $amount, $extra);
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->assertActive('incrementEach');

        return parent::incrementEach($columns, $extra);
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->assertActive('decrementEach');

        return parent::decrementEach($columns, $extra);
    }

    /**
     * @param  array<mixed>|string|null  $column
     */
    public function touch($column = null): int|false
    {
        $this->assertActive('touch');

        return parent::touch($column);
    }

    /**
     * 素のクエリビルダーへ流れる updateOrInsert も止める。
     *
     * @param  string  $method
     * @param  array<mixed>  $parameters
     */
    public function __call($method, $parameters): mixed
    {
        if (strtolower($method) === 'updateorinsert') {
            $this->assertActive($method);
        }

        return parent::__call($method, $parameters);
    }

    private function assertActive(string $method): void
    {
        if (! StateWrites::active()) {
            throw $this->blocked($method);
        }
    }

    private function blocked(string $method): LogicException
    {
        return new LogicException('状態の列を持つ '.class_basename($this->model)." は、決まった所の外で {$method} できません。");
    }

    /**
     * 列の名前だけを小文字で（kitchens.status → status・notify_emails_cc->a → notify_emails_cc）。
     */
    private static function columnName(string $key): string
    {
        $column = explode('->', $key, 2)[0];
        $dot = strrpos($column, '.');

        return strtolower(trim($dot === false ? $column : substr($column, $dot + 1), '` '));
    }
}
