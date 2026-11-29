<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Menu\TaxCategory;
use App\Models\Kitchen;
use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 出している品目（飲食料品・日替わりでない・休みでない）。
 * 店は新しく作る。店の文脈を張っているときは、その店の kitchen_id を渡す（違う店の行は BelongsToKitchen が断る）。
 *
 * @extends Factory<MenuItem>
 */
class MenuItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kitchen_id' => Kitchen::factory(),
            'name' => '弁当 '.fake()->unique()->numberBetween(1, 999999),
            'unit_price' => 600,
            'tax_category' => TaxCategory::Reduced,
            'is_daily' => false,
            'is_resting' => false,
            'sort_order' => 0,
        ];
    }

    /**
     * 日替わりの枠にする。
     */
    public function daily(): static
    {
        return $this->state(['name' => '日替わり A', 'is_daily' => true]);
    }
}
