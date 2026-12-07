<?php

declare(strict_types=1);

use App\Domain\Kitchen\BusinessDay;

// その日に店が営業するか（D-63）。日ごとの例外があれば例外、無ければ毎週の決まり。アプリも DB も起こさない。
// 2026-12-03 は木曜（ビット 8）、2026-12-05 は土曜（ビット 32）。31 は月〜金。

it('日ごとの例外と毎週の決まりから営業かを決める（:dataset）', function (int $bits, string $date, ?bool $exception, bool $expected): void {
    expect(BusinessDay::isOpen($bits, $exception, $date))->toBe($expected);
})->with([
    '無く、毎週は休みの曜日なら休み' => [31, '2026-12-05', null, false],
    '臨時休業で、毎週は営業の曜日なら休み' => [31, '2026-12-03', false, false],
    '臨時営業で、毎週は休みの曜日なら営業' => [31, '2026-12-05', true, true],
]);

it('日付が :dataset なら断る', function (string $date): void {
    BusinessDay::isOpen(31, true, $date);
})->throws(InvalidArgumentException::class)->with([
    '無い日' => ['2026-02-30'],
]);

it('営業する曜日のビットが :dataset なら、例外があっても断る', function (int $bits): void {
    BusinessDay::isOpen($bits, true, '2026-12-03');
})->throws(InvalidArgumentException::class)->with([
    '128' => [128],
]);
