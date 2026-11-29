<?php

declare(strict_types=1);

use App\Domain\Calendar\JpHolidays;

// 祝日の表を確かめる。元の jp-holidays.ts の表は 35 件（2026-01-01 から 2027-11-23 まで）。

it('表の祝日は、元の表と同じ 35 件', function (): void {
    $all = [];
    foreach ([2026, 2027] as $year) {
        foreach (range(1, 12) as $month) {
            $all += JpHolidays::inMonth($year, $month);
        }
    }

    expect($all)->toHaveCount(35);
    expect(array_key_first($all))->toBe('2026-01-01');
    expect(array_key_last($all))->toBe('2027-11-23');
});

it('年ごとの件数は 2026 年が 18 件、2027 年が 17 件', function (): void {
    $count = static function (int $year): int {
        $n = 0;
        foreach (range(1, 12) as $month) {
            $n += count(JpHolidays::inMonth($year, $month));
        }

        return $n;
    };

    expect($count(2026))->toBe(18);
    expect($count(2027))->toBe(17);
});

it(':dataset は祝日で、名前も元の表と同じ', function (string $date, string $name): void {
    expect(JpHolidays::isHoliday($date))->toBeTrue();

    [$year, $month] = array_map('intval', explode('-', $date));
    expect(JpHolidays::inMonth($year, $month)[$date])->toBe($name);
})->with([
    ['2026-01-01', '元日'],
    ['2026-01-12', '成人の日'],
    ['2026-05-06', '休日'],
    ['2026-09-22', '休日'],
    ['2027-03-22', '休日'],
    ['2027-11-23', '勤労感謝の日'],
]);

it(':dataset は祝日ではない', function (string $date): void {
    expect(JpHolidays::isHoliday($date))->toBeFalse();
})->with([
    '平日' => '2026-01-02',
    '祝日の前の日' => '2026-11-22',
    '祝日の無い月' => '2026-06-15',
    '表の最後の日より後でも、収録の年の中' => '2027-12-31',
]);

it('月の祝日は日付の順に並ぶ', function (): void {
    expect(JpHolidays::inMonth(2026, 5))->toBe([
        '2026-05-03' => '憲法記念日',
        '2026-05-04' => 'みどりの日',
        '2026-05-05' => 'こどもの日',
        '2026-05-06' => '休日',
    ]);

    expect(array_keys(JpHolidays::inMonth(2026, 9)))->toBe([
        '2026-09-21',
        '2026-09-22',
        '2026-09-23',
    ]);
});

it(':dataset 月は祝日が無く、空を返す', function (int $year, int $month): void {
    expect(JpHolidays::inMonth($year, $month))->toBe([]);
})->with([
    '2026 年 6 月' => [2026, 6],
    '2026 年 12 月' => [2026, 12],
    '2027 年 6 月' => [2027, 6],
    '2027 年 12 月' => [2027, 12],
]);

it(':dataset の月を聞くと、例外を投げる', function (int $year, int $month): void {
    JpHolidays::inMonth($year, $month);
})->with([
    '表より前の年' => [2025, 12],
    '表より後の年' => [2028, 1],
    '0 月' => [2026, 0],
    '13 月' => [2026, 13],
])->throws(OutOfRangeException::class);

it(':dataset の日を聞くと、表の外の例外を投げる', function (string $date): void {
    JpHolidays::isHoliday($date);
})->with([
    '表より前の年' => '2025-12-31',
    '表より後の年' => '2028-01-01',
])->throws(OutOfRangeException::class);

it(':dataset は日付の形でないので、例外を投げる', function (string $date): void {
    JpHolidays::isHoliday($date);
})->with([
    '空' => '',
    '区切りが違う' => '2026/01/01',
    '桁が足りない' => '2026-1-1',
    '後ろに余り' => '2026-01-01x',
    '無い日' => '2026-02-30',
])->throws(InvalidArgumentException::class);

it('表の最後の日は 2027-11-23', function (): void {
    expect(JpHolidays::coveredUntil())->toBe('2027-11-23');
});
