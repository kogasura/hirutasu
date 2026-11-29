<?php

declare(strict_types=1);

use App\Domain\Kitchen\BusinessWeekdays;

beforeEach(function (): void {
    // 営業する曜日の番号（1〜7）の一覧
    $this->openDays = fn (BusinessWeekdays $weekdays): array => array_values(array_filter(range(1, 7), $weekdays->has(...)));
});

it('fromBits は 31 を月〜金にする', function (): void {
    $weekdays = BusinessWeekdays::fromBits(31);

    expect(($this->openDays)($weekdays))->toBe([1, 2, 3, 4, 5])
        ->and($weekdays->toBits())->toBe(31);
});

it('曜日とビットは 1 つずつ決まった値で行き来する', function (int $isoDay, int $bits): void {
    $weekdays = BusinessWeekdays::fromIsoDays([$isoDay]);

    expect($weekdays->toBits())->toBe($bits)
        ->and(($this->openDays)(BusinessWeekdays::fromBits($bits)))->toBe([$isoDay]);
})->with([
    '月' => [1, 1],
    '火' => [2, 2],
    '水' => [3, 4],
    '木' => [4, 8],
    '金' => [5, 16],
    '土' => [6, 32],
    '日' => [7, 64],
]);

it('fromIsoDays は重なりを 1 つに数え、並びに左右されない', function (): void {
    expect(BusinessWeekdays::fromIsoDays([7, 1, 1, 6])->toBits())->toBe(1 + 32 + 64);
});

it('0 はどの曜日も営業しない・127 は毎日営業する', function (): void {
    expect(($this->openDays)(BusinessWeekdays::fromBits(0)))->toBe([])
        ->and(($this->openDays)(BusinessWeekdays::fromBits(127)))->toBe(range(1, 7))
        ->and(BusinessWeekdays::fromIsoDays([])->toBits())->toBe(0)
        ->and(BusinessWeekdays::fromIsoDays(range(1, 7))->toBits())->toBe(127);
});

it('fromBits は 0〜127 の外を断る', function (int $bits): void {
    expect(fn () => BusinessWeekdays::fromBits($bits))
        ->toThrow(InvalidArgumentException::class, '営業する曜日のビットは 0 から 127 です。');
})->with([
    '-1' => [-1],
    '128' => [128],
]);

it('曜日の番号は 1〜7 の外を断る', function (int $isoDay): void {
    expect(fn () => BusinessWeekdays::fromIsoDays([1, $isoDay]))
        ->toThrow(InvalidArgumentException::class, '曜日の番号は 1（月）から 7（日）です。');
    expect(fn () => BusinessWeekdays::fromBits(127)->has($isoDay))
        ->toThrow(InvalidArgumentException::class, '曜日の番号は 1（月）から 7（日）です。');
})->with([
    '0' => [0],
    '8' => [8],
]);
