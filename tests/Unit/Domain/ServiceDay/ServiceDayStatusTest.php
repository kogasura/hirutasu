<?php

declare(strict_types=1);

use App\Domain\ServiceDay\ServiceDayStatus;

// お弁当の日の状態の遷移の表を固める（設計書 §5-3）。アプリは起こさない。

it('状態の値は 3 つで、この並びの文字列', function (): void {
    // service_days_status_check と同じ並び: status IN ('OPEN','CLOSED','DISPATCHED')
    expect(array_map(fn (ServiceDayStatus $status): string => $status->value, ServiceDayStatus::cases()))
        ->toBe(['OPEN', 'CLOSED', 'DISPATCHED']);
});

// 進めてよい組は 2 つだけ。
$allowed = [
    'OPEN → CLOSED',
    'CLOSED → DISPATCHED',
];

// 3 つの状態 × 3 つの行き先の全部の組。
$transitions = [];
foreach (ServiceDayStatus::cases() as $from) {
    foreach (ServiceDayStatus::cases() as $to) {
        $key = $from->value.' → '.$to->value;
        $transitions[$key] = [$from, $to, in_array($key, $allowed, true)];
    }
}

it('canAdvanceTo は表のとおり（逆へ戻さない・飛び越さない・同じ状態のままも進めない）', function (ServiceDayStatus $from, ServiceDayStatus $to, bool $expected): void {
    expect($from->canAdvanceTo($to))->toBe($expected);
})->with($transitions);

it('表の組は 9 つで、通るのは 2 つ', function () use ($transitions, $allowed): void {
    expect($transitions)->toHaveCount(9)
        ->and(array_keys(array_filter($transitions, fn (array $row): bool => $row[2])))->toBe($allowed);
});
