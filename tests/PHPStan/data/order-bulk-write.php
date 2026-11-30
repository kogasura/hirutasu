<?php

declare(strict_types=1);

namespace App\Http\RuleData;

use App\Models\Order;

/**
 * 注文（状態の列を持つ本物のモデル）の一括の書き換えを、属性の無い所で呼ぶ（試験の見本・走らせない）。
 */
final class OrderBulkWrites
{
    public function run(): void
    {
        Order::query()->whereKey(1)->update(['status' => 'EXPIRED']);
        Order::query()->whereKey(1)->update(['refund_status' => 'SUCCEEDED']);
        Order::query()->upsert([], ['id'], ['receipt_no']);
    }
}
