<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

use App\Domain\Time\JstDate;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * お弁当の日の締切と、新規の注文の受付終了を決める 1 か所（設計書 §6-5・D-40・計画 A-2）。
 *
 * 締切は全部の店で前日 12:00（JST）。お弁当の日の行を作るときにこの値を焼き込み、作った日は行の値を正にする。
 * 受付終了は締切の 15 分前（決済画面の期限 10 分＋余裕 5 分）。受付終了ちょうどは締め側。
 * 取消の期限は締切まで（締切ちょうどは締め側）。
 * 日替わりの品名も締切を過ぎた日は変えない（締切ちょうどは過ぎた側・D-51）。
 * 店ごとに締め時刻を持つときは、ここに店の値を渡す形に変える。
 */
final class CutoffPolicy
{
    /** 受付終了は締切の何分前か（D-40） */
    public const int ORDERING_ENDS_MINUTES_BEFORE_CUTOFF = 15;

    /**
     * お弁当の日（JST の 'Y-m-d'）の締切を UTC の時刻で返す。形が違えば例外を投げる。
     */
    public static function cutoffAt(string $serviceDate): DateTimeImmutable
    {
        return JstDate::noonOfPreviousDay($serviceDate);
    }

    /**
     * 締切から、新規の注文の受付終了の時刻を返す。
     */
    public static function orderingEndsAt(DateTimeInterface $cutoffAt): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($cutoffAt)
            ->sub(new DateInterval('PT'.self::ORDERING_ENDS_MINUTES_BEFORE_CUTOFF.'M'));
    }

    /**
     * 今、新規の注文を受け付けるか。受付終了ちょうどは受け付けない。
     */
    public static function acceptsOrders(DateTimeInterface $now, DateTimeInterface $cutoffAt): bool
    {
        return $now < self::orderingEndsAt($cutoffAt);
    }

    /**
     * お弁当の日（JST の 'Y-m-d'）の締切を、今が過ぎたか。締切ちょうどは過ぎた側（D-51）。
     */
    public static function hasPassed(string $serviceDate, DateTimeInterface $now): bool
    {
        return $now >= self::cutoffAt($serviceDate);
    }
}
