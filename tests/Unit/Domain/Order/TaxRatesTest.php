<?php

declare(strict_types=1);

use App\Domain\Menu\TaxCategory;
use App\Domain\Order\TaxRates;

// 税の率と税額を、値だけで確かめる（設計書 §6-5・D-28）。アプリは起こさない。

it('率は区分で決まる :dataset', function (TaxCategory $category, string $serviceDate, int $rate): void {
    expect(TaxRates::rateFor($category, $serviceDate))->toBe($rate);
})->with([
    'REDUCED・今' => [TaxCategory::Reduced, '2026-12-07', 8],
    'STANDARD・今' => [TaxCategory::Standard, '2026-12-07', 10],
    // 1% の期間（2027-04-01〜）は法の成立を確かめてから足す（U-69）。それまでは境目の前後とも 8 のまま
    'REDUCED・2027-03-31' => [TaxCategory::Reduced, '2027-03-31', 8],
    'REDUCED・2027-04-01' => [TaxCategory::Reduced, '2027-04-01', 8],
    'STANDARD・2027-03-31' => [TaxCategory::Standard, '2027-03-31', 10],
    'STANDARD・2027-04-01' => [TaxCategory::Standard, '2027-04-01', 10],
]);

it('お弁当の日の形が違えば断る :dataset', function (string $serviceDate): void {
    TaxRates::rateFor(TaxCategory::Reduced, $serviceDate);
})->with([
    '無い日' => ['2027-02-30'],
    '区切りが違う' => ['2027/04/01'],
    '時刻つき' => ['2027-04-01 00:00:00'],
    '空' => [''],
])->throws(InvalidArgumentException::class);

it('税額は率ごとに 1 回・切り捨て（intdiv(gross*r, 100+r)） :dataset', function (int $gross, int $rate, int $tax): void {
    expect(TaxRates::taxOf($gross, $rate))->toBe($tax);
})->with([
    '0 円' => [0, 8, 0],
    '1,080 円・8%' => [1080, 8, 80],
    '1,100 円・10%' => [1100, 10, 100],
    // 1,000*8/108 = 74.07… → 74
    '1,000 円・8%（切り捨て）' => [1000, 8, 74],
    // 999*10/110 = 90.81… → 90
    '999 円・10%（切り捨て）' => [999, 10, 90],
    // 101*1/101 = 1
    '101 円・1%' => [101, 1, 1],
    // 100*1/101 = 0.99… → 0
    '100 円・1%（切り捨て）' => [100, 1, 0],
]);

it('税額の入りが違えば断る :dataset', function (int $gross, int $rate): void {
    TaxRates::taxOf($gross, $rate);
})->with([
    '負の額' => [-1, 8],
    '表に無い率 0' => [1000, 0],
    '表に無い率 5' => [1000, 5],
])->throws(InvalidArgumentException::class);

it('率ごとの合計は率の小さい順で、和が注文の amount に等しい', function (): void {
    $lines = [
        ['taxRate' => 10, 'salePrice' => 300, 'quantity' => 2],
        ['taxRate' => 8, 'salePrice' => 650, 'quantity' => 3],
        ['taxRate' => 8, 'salePrice' => 0, 'quantity' => 1],
        ['taxRate' => 1, 'salePrice' => 500, 'quantity' => 1],
        ['taxRate' => 8, 'salePrice' => 720, 'quantity' => 99],
    ];

    $amount = array_sum(array_map(fn (array $line): int => $line['salePrice'] * $line['quantity'], $lines));
    $totals = TaxRates::grossByRate($lines);

    expect($totals)->toBe([1 => 500, 8 => 650 * 3 + 720 * 99, 10 => 600])
        ->and(array_sum($totals))->toBe($amount);
});

it('明細が無ければ率ごとの合計は空', function (): void {
    expect(TaxRates::grossByRate([]))->toBe([]);
});

it('明細の値が違えば率ごとの合計を断る :dataset', function (int $taxRate, int $salePrice, int $quantity): void {
    TaxRates::grossByRate([['taxRate' => $taxRate, 'salePrice' => $salePrice, 'quantity' => $quantity]]);
})->with([
    '表に無い率' => [5, 500, 1],
    '負の売値' => [8, -1, 1],
    '数 0' => [8, 500, 0],
])->throws(InvalidArgumentException::class);
