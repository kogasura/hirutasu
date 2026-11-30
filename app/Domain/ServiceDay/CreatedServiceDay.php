<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

use App\Domain\Time\JstDate;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * 作り済みのお弁当の日（service_days の行）を ServiceCalendar に渡す値。
 * status は列の字のまま渡す（'OPEN'・'CLOSED'・'DISPATCHED'）。enum に依らない。
 * hasPaidOrPendingOrders は、その日に PAID か PENDING の注文があるか（営業する曜日を外した後も受付を続けるかを決める・D-45）。
 * serviceDate が 'Y-m-d' でなければ断る（時刻つきの字だと日付の突き合わせが黙って外れるため）。
 */
final readonly class CreatedServiceDay
{
    /**
     * @param  string  $serviceDate  JST の日付（'Y-m-d'）
     * @param  DateTimeInterface  $cutoffAt  行に焼き込んだ締切
     * @param  bool  $hasPaidOrPendingOrders  その日に PAID か PENDING の注文があるか
     *
     * @throws InvalidArgumentException serviceDate の形が違うとき
     */
    public function __construct(
        public string $serviceDate,
        public DateTimeInterface $cutoffAt,
        public string $status,
        public bool $hasPaidOrPendingOrders,
    ) {
        JstDate::startOfDay($serviceDate);
    }
}
