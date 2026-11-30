<?php

declare(strict_types=1);

use App\Domain\Time\JstDate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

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
    '23:00（JST の次の日の 08:00）' => [
        new DateTimeImmutable('2026-11-29 23:00:00', new DateTimeZone('UTC')),
        '2026-11-30',
    ],
]);

it('DATE の列のキャストの形（UTC の 00:00）の :dataset は同じ日を返す', function (DateTimeInterface $date): void {
    expect(JstDate::dateOf($date))->toBe('2026-11-29');
})->with([
    'DateTimeImmutable' => [new DateTimeImmutable('2026-11-29 00:00:00', new DateTimeZone('UTC'))],
    'Carbon' => [Carbon::parse('2026-11-29', 'UTC')->startOfDay()],
    'CarbonImmutable' => [CarbonImmutable::parse('2026-11-29', 'UTC')->startOfDay()],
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
    '区切りが違う' => ['2026/11/30'],
    '時刻つき' => ['2026-11-30 00:00:00'],
    '空' => [''],
])->throws(InvalidArgumentException::class);

it('UTC の時刻を JST の日時（Y-m-d H:i）で返し、渡した値のタイムゾーンを変えない', function (): void {
    $instant = Carbon::parse('2026-11-29 15:04:59', 'UTC');

    expect(JstDate::dateTimeOf($instant))->toBe('2026-11-30 00:04')
        ->and($instant->getTimezone()->getName())->toBe('UTC');
});
