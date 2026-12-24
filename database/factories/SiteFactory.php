<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 動いている現場（加算額は 0・キャンペーンの表示なし・止めていない）。
 *
 * @extends Factory<Site>
 */
class SiteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => '現場 '.fake()->unique()->numberBetween(1, 999999),
            // 東京都
            'prefecture' => 13,
            'address' => '千代田区丸の内 1-1-1',
            'delivery_note' => null,
            'markup' => 0,
            'campaign_on' => false,
            'campaign_ends_on' => null,
            'stopped_at' => null,
        ];
    }
}
