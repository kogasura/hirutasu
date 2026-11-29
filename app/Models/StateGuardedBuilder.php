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
 * update と insert の仲間は、渡した列に状態の列があるときだけ止める（モデルの save もここを通るため）。
 * saveQuietly・withoutEvents で saving を通らない保存も、ここで止まる。
 * upsert・increment・decrement・touch・updateOrInsert・delete・forceDelete は、列によらず止める。
 * restore も update を通るので、deleted_at を守る。
 * 書く所を静的に固めるのは Larastan のルール（StateColumnBulkWriteRule）。ここは走る時の守り。
 *
 * @template TModel of Model&HasStateColumns
 *
 * @extends Builder<TModel>
 */
final class StateGuardedBuilder extends Builder
{
    /** 行（連想配列）を渡して足すもの（小文字） */
    private const array ROW_INSERTS = ['insert', 'insertgetid', 'insertorignore', 'insertorignorereturning'];

    /** 列の名前と select を渡して足すもの（小文字） */
    private const array SELECT_INSERTS = ['insertusing', 'insertorignoreusing'];

    /**
     * 断るときの例外。モデルの側（GuardsStateColumns）も同じ文で断る。
     */
    public static function refusal(Model $model, string $method): LogicException
    {
        return new LogicException('状態の列を持つ '.class_basename($model)." は、決まった所の外で {$method} できません。");
    }

    /**
     * @param  array<mixed>  $values
     */
    public function update(array $values): int
    {
        if (! StateWrites::active() && $this->hasStateColumn(array_keys($values))) {
            throw $this->blocked('update');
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
     * soft delete（deleted_at を書く）も、物理削除も止める。
     */
    public function delete(): mixed
    {
        $this->assertActive('delete');

        return parent::delete();
    }

    public function forceDelete(): mixed
    {
        $this->assertActive('forceDelete');

        return parent::forceDelete();
    }

    /**
     * 素のクエリビルダーへ流れる updateOrInsert と insert の仲間も止める。
     *
     * @param  string  $method
     * @param  array<mixed>  $parameters
     */
    public function __call($method, $parameters): mixed
    {
        if (! StateWrites::active() && $this->blocksPassthru(strtolower($method), $parameters)) {
            throw $this->blocked($method);
        }

        return parent::__call($method, $parameters);
    }

    /**
     * @param  array<mixed>  $parameters
     */
    private function blocksPassthru(string $method, array $parameters): bool
    {
        if ($method === 'updateorinsert') {
            return true;
        }

        if (in_array($method, self::ROW_INSERTS, true)) {
            return $this->rowsHaveStateColumn($parameters[0] ?? $parameters['values'] ?? null);
        }

        if (in_array($method, self::SELECT_INSERTS, true)) {
            return $this->columnsHaveStateColumn($parameters[0] ?? $parameters['columns'] ?? null);
        }

        return false;
    }

    /**
     * 1 行（連想配列）でも、行の配列でも見る。形が分からなければ断る側に倒す。
     */
    private function rowsHaveStateColumn(mixed $values): bool
    {
        if (! is_array($values)) {
            return true;
        }

        $rows = is_array(reset($values)) ? $values : [$values];

        foreach ($rows as $row) {
            if (! is_array($row) || $this->hasStateColumn(array_keys($row))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 列の名前の並び。空なら全部の列に書くので断る。名前が文字でなければ断る。
     */
    private function columnsHaveStateColumn(mixed $columns): bool
    {
        if (! is_array($columns) || $columns === []) {
            return true;
        }

        foreach ($columns as $column) {
            if (! is_string($column) || $this->hasStateColumn([$column])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int|string>  $keys
     */
    private function hasStateColumn(array $keys): bool
    {
        $state = $this->model->stateColumns();

        foreach ($keys as $key) {
            if (in_array(self::columnName((string) $key), $state, true)) {
                return true;
            }
        }

        return false;
    }

    private function assertActive(string $method): void
    {
        if (! StateWrites::active()) {
            throw $this->blocked($method);
        }
    }

    private function blocked(string $method): LogicException
    {
        return self::refusal($this->model, $method);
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
