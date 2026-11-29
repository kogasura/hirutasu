<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 店の休業日。
 * 店は新しく作る。店の文脈を張っているときは、その店の kitchen_id を渡す（違う店の行は BelongsToKitchen が断る）。
 *
 * @extends Factory<KitchenClosure>
 */
class KitchenClosureFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kitchen_id' => Kitchen::factory(),
            // JST の日付（DATE）
            'date' => JstDate::dateOf(now()->addDays(fake()->unique()->numberBetween(1, 3650))),
        ];
    }
}
