<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * 監査の表のクエリビルダー。一括の書き換えと消しを止める（足すだけの表）。
 * DB::table('audit_logs') の素の SQL は止められないので、書く所は AuditLogger だけにする。
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
final class AuditLogBuilder extends Builder
{
    /**
     * @param  array<mixed>  $values
     */
    public function update(array $values): never
    {
        throw new LogicException('監査の行は書き換えられません。');
    }

    /**
     * @param  array<mixed>  $values
     * @param  array<mixed>|string  $uniqueBy
     * @param  array<mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        throw new LogicException('監査の行は書き換えられません。');
    }

    public function delete(): never
    {
        throw new LogicException('監査の行は消せません。');
    }

    public function forceDelete(): never
    {
        throw new LogicException('監査の行は消せません。');
    }

    /**
     * @param  Expression|string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): never
    {
        throw new LogicException('監査の行は書き換えられません。');
    }

    /**
     * @param  Expression|string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): never
    {
        throw new LogicException('監査の行は書き換えられません。');
    }

    /**
     * @param  string|null  $column
     */
    public function touch($column = null): never
    {
        throw new LogicException('監査の行は書き換えられません。');
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): never
    {
        throw new LogicException('監査の行は書き換えられません。');
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): never
    {
        throw new LogicException('監査の行は書き換えられません。');
    }

    /**
     * 素のクエリビルダーへ流れる書き換え・消し（updateOrInsert・truncate など）も止める。
     *
     * @param  string  $method
     * @param  array<mixed>  $parameters
     */
    public function __call($method, $parameters): mixed
    {
        $blocked = ['updateorinsert', 'updatefrom', 'truncate', 'insertorignore', 'insertusing', 'insertorignoreusing'];
        if (in_array(strtolower($method), $blocked, true)) {
            throw new LogicException('監査の行は、AuditLogger の write でだけ書けます。');
        }

        return parent::__call($method, $parameters);
    }
}
