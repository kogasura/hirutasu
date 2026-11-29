<?php

declare(strict_types=1);

namespace Database\Factories\Concerns;

use App\Support\StateWrites;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;

/**
 * 状態の列（StateWrites）を書く印を立てて保存する。テストの道具なので、決まった所の外でも作れるようにする。
 *
 * @phpstan-require-extends Factory
 */
trait StoresWithStateWrites
{
    protected function store(Collection $results): void
    {
        StateWrites::run(fn () => parent::store($results));
    }
}
