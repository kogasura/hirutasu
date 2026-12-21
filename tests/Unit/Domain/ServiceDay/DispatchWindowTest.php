<?php

declare(strict_types=1);

use App\Domain\ServiceDay\DispatchWindow;

// 締めて送るかの判定を、値だけで確かめる。アプリも DB も起こさない。時刻は JST の字で書き、UTC にして渡す。

function dispatchJst(string $time): DateTimeImmutable
{
    return (new DateTimeImmutable($time, new DateTimeZone('Asia/Tokyo')))->setTimezone(new DateTimeZone('UTC'));
}

it(':dataset は :expected', function (string $serviceDate, string $cutoff, string $now, bool $hasPending, DispatchWindow $expected): void {
    expect(DispatchWindow::decide($serviceDate, dispatchJst($cutoff), dispatchJst($now), $hasPending))->toBe($expected);
})->with([
    '締切の 1 秒前' => ['2026-12-23', '2026-12-22 20:00', '2026-12-22 19:59:59', false, DispatchWindow::Wait],
    '締切ちょうど' => ['2026-12-23', '2026-12-22 20:00', '2026-12-22 20:00', false, DispatchWindow::Close],
    'PENDING があって締切から 19 分 59 秒' => ['2026-12-23', '2026-12-22 20:00', '2026-12-22 20:19:59', true, DispatchWindow::Wait],
    'PENDING があって締切から 20 分ちょうど' => ['2026-12-23', '2026-12-22 20:00', '2026-12-22 20:20', true, DispatchWindow::Close],
    '締切から 12 時間ちょうど' => ['2026-12-23', '2026-12-22 20:00', '2026-12-23 08:00', false, DispatchWindow::TooLate],
    '当日 9:00 締切で正午の 1 秒前' => ['2026-12-23', '2026-12-23 09:00', '2026-12-23 11:59:59', false, DispatchWindow::Close],
    '当日 9:00 締切で正午ちょうど' => ['2026-12-23', '2026-12-23 09:00', '2026-12-23 12:00', false, DispatchWindow::TooLate],
    '当日 12:00 締切（正午の柵を当てない）' => ['2026-12-23', '2026-12-23 12:00', '2026-12-23 12:00', false, DispatchWindow::Close],
    '当日 20:00 締切（正午の柵を当てない）' => ['2026-12-23', '2026-12-23 20:00', '2026-12-23 20:00', false, DispatchWindow::Close],
    'お弁当の日が昨日' => ['2026-12-22', '2026-12-22 20:00', '2026-12-23 00:00', false, DispatchWindow::TooLate],
]);
