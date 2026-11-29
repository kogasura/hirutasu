<?php

declare(strict_types=1);

namespace App\Services\RuleData;

use App\Models\RuleData\StatefulKitchen;
use App\Support\Database\UnscopedAccess;

/**
 * 属性を付けた Services のクラスでは、一括の書き換えもエラーにしない（試験の見本・走らせない）。
 */
#[UnscopedAccess(reason: '試験の見本。状態の列を決まった所で書く。')]
final class AllowedBulkWrite
{
    public function run(): void
    {
        StatefulKitchen::query()->update(['status' => 'APPROVED']);
        StatefulKitchen::insert([]);
    }
}
