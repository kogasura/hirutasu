<?php

declare(strict_types=1);

namespace App\Domain\Kitchen;

use InvalidArgumentException;

/**
 * 店の営業する曜日（設計書 §6-2 K-9）。kitchens.business_weekdays のビットと曜日を行き来する。
 * 曜日は ISO の番号（月＝1〜日＝7）。ビットは月＝1・火＝2・水＝4・木＝8・金＝16・土＝32・日＝64。
 */
final readonly class BusinessWeekdays
{
    private const int MAX_BITS = 127;

    private function __construct(private int $bits) {}

    /**
     * ビットから作る。0〜127 の外は例外。
     */
    public static function fromBits(int $bits): self
    {
        if ($bits < 0 || $bits > self::MAX_BITS) {
            throw new InvalidArgumentException('営業する曜日のビットは 0 から 127 です。');
        }

        return new self($bits);
    }

    /**
     * 曜日（ISO の番号）の一覧から作る。重なりは 1 つに数える。
     *
     * @param  list<int>  $isoDays
     */
    public static function fromIsoDays(array $isoDays): self
    {
        $bits = 0;

        foreach ($isoDays as $isoDay) {
            $bits |= self::bit($isoDay);
        }

        return new self($bits);
    }

    /**
     * その曜日（ISO の番号）に営業するか。
     */
    public function has(int $isoDay): bool
    {
        return ($this->bits & self::bit($isoDay)) !== 0;
    }

    public function toBits(): int
    {
        return $this->bits;
    }

    private static function bit(int $isoDay): int
    {
        if ($isoDay < 1 || $isoDay > 7) {
            throw new InvalidArgumentException('曜日の番号は 1（月）から 7（日）です。');
        }

        return 1 << ($isoDay - 1);
    }
}
