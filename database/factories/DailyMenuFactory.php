<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Time\JstDate;
use App\Models\DailyMenu;
use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 日替わりの枠のお弁当の日の品名。
 * 枠を渡さなければ、日替わりの枠（と店）を新しく作り、その店の id を kitchen_id に使う（複合 FK）。
 * 店の文脈を張っているときは forItem でその店の枠を渡す。
 *
 * @extends Factory<DailyMenu>
 */
class DailyMenuFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $item = null;

        return [
            'menu_item_id' => function () use (&$item): int {
                $item = MenuItem::factory()->daily()->create();

                return $item->id;
            },
            'kitchen_id' => function () use (&$item): ?int {
                return $item instanceof MenuItem ? $item->kitchen_id : null;
            },
            // JST の日付（DATE）
            'service_date' => JstDate::dateOf(now()->addDays(fake()->unique()->numberBetween(1, 3650))),
            'name' => '唐揚げ弁当',
        ];
    }

    /**
     * その枠の品名にする（kitchen_id も枠の店にそろえる）。
     */
    public function forItem(MenuItem $item): static
    {
        return $this->state(['menu_item_id' => $item->id, 'kitchen_id' => $item->kitchen_id]);
    }
}
