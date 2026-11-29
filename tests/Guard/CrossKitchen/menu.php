<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\MenuItem;

/*
| 店をまたぐテスト（tests/Guard/CrossKitchenTest.php）に、メニューの route の引数を登録する。
| {menuItem}: 店の品目。印は品名（店の id を # で挟み、ほかの店の品名の一部にならないようにする）。
*/
return [
    'menuItem' => function (Kitchen $kitchen): array {
        $item = MenuItem::factory()->create([
            'kitchen_id' => $kitchen->id,
            'name' => '店をまたぐ弁当 #'.$kitchen->id.'#',
        ]);

        return ['value' => $item->id, 'marks' => [$item->name]];
    },
];
