<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 止めていない（disabled_at が null の）ログインだけを引く provider（設計書 §6-1 O-7・§11-4 の 9・§11-5 の 5）。
 * 消した行（soft delete）は、モデルの SoftDeletes が外す。
 * id・「ログインしたまま」のトークン・メールとパスワードの 3 つの引き方は、どれも newModelQuery を通る。
 * guard は要求のたびに id から引き直すので、止めたログインは次の要求でログインしていない扱いになる。
 */
final class ActiveEloquentUserProvider extends EloquentUserProvider
{
    /**
     * @template TModel of Model
     *
     * @param  TModel|null  $model
     * @return Builder<TModel>
     */
    protected function newModelQuery($model = null): Builder
    {
        $query = parent::newModelQuery($model);

        return $query->whereNull($query->qualifyColumn('disabled_at'));
    }
}
