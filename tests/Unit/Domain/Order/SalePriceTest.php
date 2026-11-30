<?php

declare(strict_types=1);

use App\Domain\Order\SalePrice;

// 売値（店の価格＋加算額）を、値だけで確かめる（設計書 §6-5）。アプリは起こさない。

it('売値は店の価格と加算額の和 :dataset', function (int $unitPrice, int $markup, int $sale): void {
    expect(SalePrice::of($unitPrice, $markup))->toBe($sale);
})->with([
    '加算額 0' => [650, 0, 650],
    '加算額あり' => [650, 50, 700],
    '店の価格 0' => [0, 100, 100],
    '加算額の上限 10,000' => [650, 10000, 10650],
]);

it('入りが範囲の外なら断る :dataset', function (int $unitPrice, int $markup): void {
    SalePrice::of($unitPrice, $markup);
})->with([
    '負の店の価格' => [-1, 0],
    '負の加算額' => [650, -1],
    '加算額 10,001' => [650, 10001],
])->throws(InvalidArgumentException::class);
