<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Domain\Time\JstDate;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use InvalidArgumentException;

/**
 * JST の日付（DATE）の列に書く形をそろえる（設計書 §8）。
 * 'Y-m-d' の字はそのまま書く。時刻（DateTimeInterface）は JstDate::dateOf で JST の日付にして書く。
 * それ以外の形は断る。読むのは列の cast（immutable_date）に任せる。
 */
trait WritesJstDates
{
    /**
     * @return Attribute<never, mixed>
     */
    protected static function jstDate(): Attribute
    {
        return Attribute::set(static fn (mixed $value): string => self::toJstDate($value));
    }

    private static function toJstDate(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return JstDate::dateOf($value);
        }

        if (is_string($value)) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($parsed !== false && $parsed->format('Y-m-d') === $value) {
                return $value;
            }
        }

        throw new InvalidArgumentException("JST の日付は 'Y-m-d' の字か DateTimeInterface で渡してください。");
    }
}
