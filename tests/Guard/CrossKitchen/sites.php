<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\Site;
use App\Models\SiteQr;

/*
| 店をまたぐテスト（tests/Guard/CrossKitchenTest.php）に、進み具合（K-11）の route の引数を登録する。
| {site}: その店の QR がある現場。印は現場の名前。
*/
return [
    'site' => function (Kitchen $kitchen): array {
        $site = Site::factory()->create(['name' => '店'.$kitchen->id.'だけの現場']);
        SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);

        return ['value' => $site->id, 'marks' => [$site->name]];
    },
];
