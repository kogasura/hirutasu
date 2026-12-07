<?php

declare(strict_types=1);

use App\Services\Kitchen\ClosureCalendar;

/*
| 店をまたぐテスト（tests/Guard/CrossKitchenTest.php）に、日の画面（D-63）の route の引数を登録する。
| {date}: 今日（JST）。日付は店の物でないので (a) から外す（row: false）。日の画面に店ごとの字は出ないので、印は無い。
| ほかの店の例外の行を読まないことは tests/Feature/Kitchen/ShopDayTest.php で見る。
*/
return [
    'date' => fn (): array => ['value' => ClosureCalendar::today(), 'marks' => [], 'row' => false],
];
