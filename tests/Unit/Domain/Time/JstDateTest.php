<?php

declare(strict_types=1);

use App\Domain\Time\JstDate;
use Carbon\Carbon;

// JST の日付への変換を、値だけで確かめる。アプリも DB も起こさない。

it('UTC の :dataset は JST の日付で返す', function (DateTimeInterface $instant, string $expected): void {
    expect(JstDate::dateOf($instant))->toBe($expected);
})->with([
    '14:59:59.999999（JST の 23:59:59）' => [
        new DateTimeImmutable('2026-11-29 14:59:59.999999', new DateTimeZone('UTC')),
        '2026-11-29',
    ],
    '15:00:00（JST の次の日の 00:00）' => [
        new DateTimeImmutable('2026-11-29 15:00:00', new DateTimeZone('UTC')),
        '2026-11-30',
    ],
]);

it('DATE の列のキャストの形（UTC の 00:00）の :dataset は同じ日を返す', function (DateTimeInterface $date): void {
    expect(JstDate::dateOf($date))->toBe('2026-11-29');
})->with([
    'Carbon' => [Carbon::parse('2026-11-29', 'UTC')->startOfDay()],
]);

it('JST の時刻はそのままの日を返す', function (): void {
    $instant = new DateTimeImmutable('2026-11-29 23:59:59', new DateTimeZone('Asia/Tokyo'));

    expect(JstDate::dateOf($instant))->toBe('2026-11-29');
});

it('渡した値のタイムゾーンを変えない', function (): void {
    $instant = Carbon::parse('2026-11-29 15:00:00', 'UTC');

    JstDate::dateOf($instant);

    expect($instant->getTimezone()->getName())->toBe('UTC');
});

it('JST の日付の 00:00 を UTC の時刻で返す', function (): void {
    $start = JstDate::startOfDay('2026-11-30');

    expect($start->format('Y-m-d H:i:s.u'))->toBe('2026-11-29 15:00:00.000000')
        ->and($start->getTimezone()->getName())->toBe('UTC')
        ->and(JstDate::dateOf($start))->toBe('2026-11-30');
});

it('形の違う日付 :dataset は断る', function (string $date): void {
    JstDate::startOfDay($date);
})->with([
    '無い日' => ['2026-02-30'],
])->throws(InvalidArgumentException::class);

it('UTC の時刻を JST の日時（Y-m-d H:i）で返し、渡した値のタイムゾーンを変えない', function (): void {
    $instant = Carbon::parse('2026-11-29 15:04:59', 'UTC');

    expect(JstDate::dateTimeOf($instant))->toBe('2026-11-30 00:04')
        ->and($instant->getTimezone()->getName())->toBe('UTC');
});

it('JST の日付 :dataset の曜日を ISO の番号で返す', function (string $date, int $expected): void {
    expect(JstDate::isoWeekdayOf($date))->toBe($expected);
})->with([
    '金' => ['2026-12-04', 5],
]);

it('n 日前の m 分（JST）を UTC の時刻で返す（:dataset）', function (string $date, string $utc, string $jst): void {
    $noon = JstDate::minuteOfDaysBefore($date, 1, 720);

    expect($noon->format('Y-m-d H:i:s.u'))->toBe($utc)
        ->and($noon->getTimezone()->getName())->toBe('UTC')
        ->and(JstDate::dateTimeOf($noon))->toBe($jst);
})->with([
    '年をまたぐ前日 12:00' => ['2027-01-01', '2026-12-31 03:00:00.000000', '2026-12-31 12:00'],
]);

it('曜日と n 日前の m 分は形の違う日付 :dataset を断る', function (string $date): void {
    expect(fn () => JstDate::isoWeekdayOf($date))->toThrow(InvalidArgumentException::class)
        ->and(fn () => JstDate::minuteOfDaysBefore($date, 1, 720))->toThrow(InvalidArgumentException::class);
})->with([
    '空' => [''],
]);
