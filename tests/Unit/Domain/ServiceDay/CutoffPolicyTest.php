<?php

declare(strict_types=1);

use App\Domain\ServiceDay\CutoffPolicy;
use Carbon\CarbonImmutable;

// 締切と受付終了を、値だけで確かめる。アプリも DB も起こさない。

it('締切はお弁当の日の前の日の 12:00（JST）で、UTC の時刻で返す', function (): void {
    $cutoff = CutoffPolicy::cutoffAt('2026-12-01');

    expect($cutoff->format('Y-m-d H:i:s.u'))->toBe('2026-11-30 03:00:00.000000')
        ->and($cutoff->getTimezone()->getName())->toBe('UTC');
});

it('締切は土日でも前の日にする（月曜の日は日曜の 12:00）', function (): void {
    expect(CutoffPolicy::cutoffAt('2026-12-07')->format('Y-m-d H:i:s'))->toBe('2026-12-06 03:00:00');
});

it('受付終了は締切の 15 分前で、渡した値のタイムゾーンを変えない', function (): void {
    $cutoff = CarbonImmutable::parse('2026-11-30 03:00:00', 'UTC');

    expect(CutoffPolicy::orderingEndsAt($cutoff)->format('Y-m-d H:i:s.u'))->toBe('2026-11-30 02:45:00.000000')
        ->and(CutoffPolicy::ORDERING_ENDS_MINUTES_BEFORE_CUTOFF)->toBe(15)
        ->and($cutoff->format('Y-m-d H:i:s'))->toBe('2026-11-30 03:00:00')
        ->and($cutoff->getTimezone()->getName())->toBe('UTC');
});

it('今が :dataset なら受け付けるかは :expected', function (string $now, bool $expected): void {
    $cutoff = new DateTimeImmutable('2026-11-30 03:00:00', new DateTimeZone('UTC'));

    expect(CutoffPolicy::acceptsOrders(new DateTimeImmutable($now, new DateTimeZone('UTC')), $cutoff))->toBe($expected);
})->with([
    '受付終了の 1 マイクロ秒前' => ['2026-11-30 02:44:59.999999', true],
    '受付終了ちょうど' => ['2026-11-30 02:45:00.000000', false],
    '受付終了と締切の間' => ['2026-11-30 02:50:00.000000', false],
    '締切ちょうど' => ['2026-11-30 03:00:00.000000', false],
    '締切の後' => ['2026-11-30 03:00:00.000001', false],
]);

it('受け付けるかはタイムゾーンの違う時刻でも同じ時点で比べる', function (): void {
    $cutoff = new DateTimeImmutable('2026-11-30 03:00:00', new DateTimeZone('UTC'));

    expect(CutoffPolicy::acceptsOrders(new DateTimeImmutable('2026-11-30 11:44:59', new DateTimeZone('Asia/Tokyo')), $cutoff))->toBeTrue()
        ->and(CutoffPolicy::acceptsOrders(new DateTimeImmutable('2026-11-30 11:45:00', new DateTimeZone('Asia/Tokyo')), $cutoff))->toBeFalse();
});

it('締切は形の違う日付を断る', function (): void {
    CutoffPolicy::cutoffAt('2026-02-30');
})->throws(InvalidArgumentException::class);
