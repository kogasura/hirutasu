<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Kitchen;
use App\Models\KitchenClosure;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 店の日ごとの例外。既定は臨時休業（is_open が false）。臨時営業は open()。
 * 店は新しく作る。店の文脈を張っているときは、その店の kitchen_id を渡す（違う店の行は BelongsToKitchen が断る）。
 *
 * @extends Factory<KitchenClosure>
 */
class KitchenClosureFactory extends Factory
{
    /** 次の行の日の連番。決まった日から 1 日ずつ進める（今の時刻と乱数に頼らない） */
    private static int $nextDay = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kitchen_id' => Kitchen::factory(),
            // JST の日付（DATE）
            'date' => CarbonImmutable::parse('2030-01-01')->addDays(self::$nextDay++)->toDateString(),
            'is_open' => false,
        ];
    }

    /**
     * 臨時営業（毎週は休みの日を営業する）。
     */
    public function open(): static
    {
        return $this->state(['is_open' => true]);
    }
}
