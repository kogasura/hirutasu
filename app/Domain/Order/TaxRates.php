<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Domain\Menu\TaxCategory;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * 消費税の率と税額を決める 1 か所（設計書 §6-5・D-28）。
 *
 * 率は品目の税の区分 × お弁当の日で決める。今は REDUCED＝8・STANDARD＝10 で、日によって変わらない。
 * 飲食料品 1% の期間（2027-04-01〜2029-03-31）は、法の成立を確かめてから rateFor に足す（§19 U-69）。
 * 値は order_lines.tax_rate の CHECK（IN (1,8,10)）と同じ。値を足すときは CHECK も作り直す。
 */
final class TaxRates
{
    /** @var list<int> */
    private const array ALLOWED = [1, 8, 10];

    /**
     * 区分とお弁当の日（JST の 'Y-m-d'）の率（%）。日付の形が違えば例外を投げる。
     */
    public static function rateFor(TaxCategory $category, string $serviceDate): int
    {
        self::assertDate($serviceDate);

        return match ($category) {
            TaxCategory::Reduced => 8,
            TaxCategory::Standard => 10,
        };
    }

    /**
     * 税込みの額に含まれる税額（円）。注文 1 件・率ごとに 1 回、切り捨てる（intdiv(gross*r, 100+r)）。
     */
    public static function taxOf(int $gross, int $rate): int
    {
        if ($gross < 0) {
            throw new InvalidArgumentException('税込みの額は 0 以上です。');
        }

        self::assertRate($rate);

        return intdiv($gross * $rate, 100 + $rate);
    }

    /**
     * 明細を率ごとに足した税込みの額（率 => 円・率の小さい順）。全部の和が注文の amount になる。
     *
     * @param  list<array{taxRate: int, salePrice: int, quantity: int}>  $lines
     * @return array<int, int>
     */
    public static function grossByRate(array $lines): array
    {
        $totals = [];

        foreach ($lines as $line) {
            self::assertRate($line['taxRate']);

            if ($line['salePrice'] < 0) {
                throw new InvalidArgumentException('売値は 0 以上です。');
            }

            if ($line['quantity'] < 1) {
                throw new InvalidArgumentException('数は 1 以上です。');
            }

            $totals[$line['taxRate']] = ($totals[$line['taxRate']] ?? 0) + $line['salePrice'] * $line['quantity'];
        }

        ksort($totals);

        return $totals;
    }

    private static function assertRate(int $rate): void
    {
        if (! in_array($rate, self::ALLOWED, true)) {
            throw new InvalidArgumentException('税の率は 1・8・10 のどれかです。');
        }
    }

    private static function assertDate(string $date): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('お弁当の日は Y-m-d の形で渡してください。');
        }
    }
}
