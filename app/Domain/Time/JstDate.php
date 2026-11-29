<?php

declare(strict_types=1);

namespace App\Domain\Time;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * 時刻を JST の日付に直す 1 か所（設計書 §8）。
 * アプリも DB も UTC で持ち、お弁当の日などの JST の日付はここで決める。
 */
final class JstDate
{
    private const TIMEZONE = 'Asia/Tokyo';

    /**
     * その時刻の JST の日付を 'Y-m-d' で返す。
     * DATE の列のキャスト（UTC の 00:00）を渡しても、同じ日になる（JST の 09:00）。
     */
    public static function dateOf(DateTimeInterface $instant): string
    {
        return DateTimeImmutable::createFromInterface($instant)
            ->setTimezone(new DateTimeZone(self::TIMEZONE))
            ->format('Y-m-d');
    }
}
