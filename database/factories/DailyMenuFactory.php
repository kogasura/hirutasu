<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DailyMenu;
use App\Models\MenuItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 日替わりの枠のお弁当の日の品名。
 * 枠を渡さなければ、日替わりの枠（と店）を新しく作り、その店の id を kitchen_id に使う（複合 FK）。
 * 店の文脈を張っているときは forItem でその店の枠を渡す。
 * for と recycle は使えない（kitchen_id がそろわない）。枠を決めるときは必ず forItem を使う。
 *
 * @extends Factory<DailyMenu>
 */
class DailyMenuFactory extends Factory
{
    /** 次の行の日の連番。決まった日から 1 日ずつ進める（今の時刻と乱数に頼らない） */
    private static int $nextDay = 0;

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
            'service_date' => CarbonImmutable::parse('2030-01-01')->addDays(self::$nextDay++)->toDateString(),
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
