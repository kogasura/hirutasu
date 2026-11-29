<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use Database\Factories\Concerns\StoresWithStateWrites;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 登録した直後の店（DRAFT・店名は空）。
 *
 * @extends Factory<Kitchen>
 */
class KitchenFactory extends Factory
{
    use StoresWithStateWrites;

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
}
