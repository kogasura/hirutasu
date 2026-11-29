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
