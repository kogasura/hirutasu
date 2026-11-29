<?php

declare(strict_types=1);

namespace App\Support\RuleData;

use App\Models\RuleData\StatefulKitchen;
use App\Support\Database\UnscopedAccess;

/**
 * 属性を付けた Support のクラスでも、一括の書き換えをエラーにしない（試験の見本・走らせない）。
 */
#[UnscopedAccess(reason: '試験の見本。状態の列を決まった所で書く。')]
final class AllowedSupportBulkWrite
{
    public function run(StatefulKitchen $kitchen): void
    {
        StatefulKitchen::query()->update(['status' => 'APPROVED']);
        $kitchen->increment('quota');
    }
}
