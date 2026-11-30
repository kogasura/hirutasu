<?php

declare(strict_types=1);

namespace App\Http\RuleData;

use App\Models\ServiceDay;

/**
 * お弁当の日（状態の列を持つ本物のモデル）の一括の書き換えを、属性の無い所で呼ぶ（試験の見本・走らせない）。
 */
final class ServiceDayBulkWrites
{
    public function run(ServiceDay $day): void
    {
        ServiceDay::query()->whereKey(1)->update(['status' => 'CLOSED']);
        ServiceDay::query()->upsert([], ['kitchen_id', 'service_date'], ['id']);
        ServiceDay::query()->insert([]);
        $day->newQuery()->update(['status' => 'CLOSED']);

        // ここから下はエラーにしない（1 行ずつの save は saving の守りを通る）
        $day->save();
        ServiceDay::query()->whereKey(1)->first();
    }
}
