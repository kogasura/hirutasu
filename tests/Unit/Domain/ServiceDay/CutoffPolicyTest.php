<?php

declare(strict_types=1);

use App\Domain\ServiceDay\CutoffPolicy;
use App\Domain\ServiceDay\CutoffRule;
use Carbon\CarbonImmutable;

// 締切と受付終了を、値だけで確かめる。アプリも DB も起こさない。

it('締切は店の決まり :dataset の時刻（JST）で、UTC の時刻で返す', function (CutoffRule $rule, string $utc): void {
    $cutoff = CutoffPolicy::cutoffAt('2026-12-01', $rule);

    expect($cutoff->format('Y-m-d H:i:s.u'))->toBe($utc)
        ->and($cutoff->getTimezone()->getName())->toBe('UTC');
})->with([
    '既定（前日 12:00）' => [CutoffRule::default(), '2026-11-30 03:00:00.000000'],
    '当日 9:00' => [new CutoffRule(0, 540), '2026-12-01 00:00:00.000000'],
    '2 日前 18:00' => [new CutoffRule(2, 1080), '2026-11-29 09:00:00.000000'],
]);

it('締切の決まりは範囲の外 :dataset を断る', function (int $daysBefore, int $minute): void {
    new CutoffRule($daysBefore, $minute);
})->throws(InvalidArgumentException::class)->with([
    '3 日前' => [3, 720],
    '5:30' => [1, 330],
    '20:30' => [1, 1230],
    '30 分ごとでない' => [1, 735],
]);

it('受付終了は締切の 15 分前', function (): void {
    $cutoff = CarbonImmutable::parse('2026-11-30 03:00:00', 'UTC');

    expect(CutoffPolicy::orderingEndsAt($cutoff)->format('Y-m-d H:i:s.u'))->toBe('2026-11-30 02:45:00.000000');
});

it('今が :dataset なら受け付けるかは :expected', function (string $now, bool $expected): void {
    $cutoff = new DateTimeImmutable('2026-11-30 03:00:00', new DateTimeZone('UTC'));

    expect(CutoffPolicy::acceptsOrders(new DateTimeImmutable($now, new DateTimeZone('UTC')), $cutoff))->toBe($expected);
})->with([
    '受付終了の 1 マイクロ秒前' => ['2026-11-30 02:44:59.999999', true],
    '受付終了ちょうど' => ['2026-11-30 02:45:00.000000', false],
    '締切の後' => ['2026-11-30 03:00:00.000001', false],
]);

it('締切は形の違う日付を断る', function (): void {
    CutoffPolicy::cutoffAt('2026-02-30', CutoffRule::default());
})->throws(InvalidArgumentException::class);
