<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

use DateTimeImmutable;

/**
 * 受付中のお弁当の日（ServiceCalendar の答え）。時刻は全部 UTC。
 */
final readonly class AcceptingServiceDay
{
    /**
     * @param  string  $serviceDate  JST の日付（'Y-m-d'）
     * @param  DateTimeImmutable  $cutoffAt  締切。作り済みの日は行の値、まだ無い日は店の決まりでの CutoffPolicy の値
     * @param  DateTimeImmutable  $orderingEndsAt  新規の注文の受付終了（締切の 15 分前）
     * @param  DateTimeImmutable  $cancelableUntil  取消の期限（締切まで）
     */
    public function __construct(
        public string $serviceDate,
        public DateTimeImmutable $cutoffAt, // @phpstan-ignore shipmonk.deadProperty.neverRead (締切の値。ServiceCalendarTest が確かめる。画面は orderingEndsAt と cancelableUntil を読む)
        public DateTimeImmutable $orderingEndsAt,
        public DateTimeImmutable $cancelableUntil,
    ) {}
}
