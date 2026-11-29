<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Support\Crypto\Tokens;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 品目の写真の印（JPEG・中身のファイルは置かない）。
 * 品目を渡さなければ、品目（と店）を新しく作り、その店の id を kitchen_id に使う（複合 FK）。
 * 店の文脈を張っているときは forItem でその店の品目を渡す。
 * for と recycle は使えない（kitchen_id がそろわない）。品目を決めるときは必ず forItem を使う。
 *
 * @extends Factory<MenuItemImage>
 */
class MenuItemImageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $item = null;

        return [
            'menu_item_id' => function () use (&$item): int {
                $item = MenuItem::factory()->create();

                return $item->id;
            },
            'kitchen_id' => function () use (&$item): ?int {
                return $item instanceof MenuItem ? $item->kitchen_id : null;
            },
            'public_key' => Tokens::generate(),
            'content_type' => 'image/jpeg',
            'byte_size' => 102400,
        ];
    }

    /**
     * その品目の写真にする（kitchen_id も品目の店にそろえる）。
     */
    public function forItem(MenuItem $item): static
    {
        return $this->state(['menu_item_id' => $item->id, 'kitchen_id' => $item->kitchen_id]);
    }
}
