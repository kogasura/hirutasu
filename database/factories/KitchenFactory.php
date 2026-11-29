<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Support\StateWrites;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;

/**
 * 登録した直後の店（DRAFT・店名は空）。
 *
 * @extends Factory<Kitchen>
 */
class KitchenFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => '',
            'status' => KitchenStatus::Draft,
            'notify_email' => fake()->unique()->safeEmail(),
        ];
    }

    /**
     * 状態の列（StateWrites）を書く印を立てて保存する。テストの道具なので、決まった所の外でも作れるようにする。
     *
     * @param  Collection<int, Kitchen>  $results
     */
    protected function store(Collection $results): void
    {
        StateWrites::run(fn () => parent::store($results));
    }
}
