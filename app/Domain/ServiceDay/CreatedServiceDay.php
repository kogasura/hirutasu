<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

use DateTimeInterface;

/**
 * 作り済みのお弁当の日（service_days の行）を ServiceCalendar に渡す値。
 * status は列の字のまま渡す（'OPEN'・'CLOSED'・'DISPATCHED'）。enum に依らない。
 */
final readonly class CreatedServiceDay
{
    /**
     * @param  string  $serviceDate  JST の日付（'Y-m-d'）
     * @param  DateTimeInterface  $cutoffAt  行に焼き込んだ締切
     */
    public function __construct(
        public string $serviceDate,
        public DateTimeInterface $cutoffAt,
        public string $status,
    ) {}
}
