<?php

declare(strict_types=1);

namespace App\Domain\ServiceDay;

use App\Domain\Kitchen\BusinessDay;
use App\Domain\Time\JstDate;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * 受付中のお弁当の日を計算する（設計書 §6-5・計画 A-1）。
 *
 * お弁当の日の行は最初の注文で作るので、行が無くても営業する曜日・日ごとの例外・店の締切の決まり（CutoffRule・D-67）から受付中の日を出す。
 * 営業するかは BusinessDay（日ごとの例外があれば例外、無ければ毎週の決まり・D-63）。臨時営業の日は出し、臨時休業の日は出さない。
 * 行がある日は、行の締切と status を正にする（OPEN の日だけ出す）。
 * 営業する曜日を外した後も受付を続けるのは、PAID か PENDING の注文がある日だけ（D-45・M3 の計画 A-17・休業日の決まりとそろえる）。
 * 行があっても注文が EXPIRED か CANCELED だけの日は、行の無い日と同じく営業するかで決める。臨時休業の日なら、注文があっても出さない。
 * 祝日は計算で除かない。休業日として登録した日だけを除く（H-11）。
 * 日ごとの例外は「日付（JST の 'Y-m-d'）=> 営業するか」の形で受ける（true＝臨時営業・false＝臨時休業・kitchen_closures.is_open）。
 */
final class ServiceCalendar
{
    /** 出す日の数（近い順・§6-5） */
    public const int MAX_DAYS = 5;

    /** 受け付けるのは今日（JST）から何日先までか。カードの仮押さえが切れる前（American Express は 7 日）に締めて確定するため（D-116） */
    public const int MAX_DAYS_AHEAD = 6;

    /** 今日から探す日の数（nextServiceDate と、行と例外を引く範囲）。営業する曜日が 0 の店でも、ここで止まる */
    public const int SEARCH_DAYS = 60;

    /** 受け付ける行の status（service_days.status の字） */
    private const string OPEN = 'OPEN';

    /**
     * 受付中の日を、今日（JST）から 6 日先までの中で近い順に最大 5 件返す。今日より前の日と、受付終了を過ぎた日は出さない。
     *
     * @param  DateTimeInterface  $now  今の時刻
     * @param  int  $businessWeekdayBits  kitchens.business_weekdays（0〜127）
     * @param  array<string, bool>  $exceptions  日ごとの例外（JST の 'Y-m-d' => 営業するか）
     * @param  list<CreatedServiceDay>  $createdDays  作り済みのお弁当の日
     * @param  CutoffRule  $cutoffRule  店の締切の決まり（行の無い日の締切に使う）
     * @return list<AcceptingServiceDay>
     *
     * @throws InvalidArgumentException 例外の日付の形が 'Y-m-d' でないとき・営業する曜日のビットが 0〜127 の外のとき
     */
    public static function acceptingDays(
        DateTimeInterface $now,
        int $businessWeekdayBits,
        array $exceptions,
        array $createdDays,
        CutoffRule $cutoffRule,
    ): array {
        self::assertDates(array_keys($exceptions));

        $created = [];
        foreach ($createdDays as $day) {
            $created[$day->serviceDate] = $day;
        }

        $todayStart = JstDate::startOfDay(JstDate::dateOf($now));
        $accepting = [];

        for ($offset = 0; $offset <= self::MAX_DAYS_AHEAD && count($accepting) < self::MAX_DAYS; $offset++) {
            // UTC にも JST にも夏時間は無いので、今日の 0:00（JST）に n 日足すと n 日後の 0:00 になる。
            $date = JstDate::dateOf($todayStart->add(new DateInterval("P{$offset}D")));

            $row = $created[$date] ?? null;

            if (! self::serves($date, $businessWeekdayBits, $exceptions[$date] ?? null, $row)) {
                continue;
            }

            if ($row !== null && $row->status !== self::OPEN) {
                continue;
            }

            $cutoffAt = $row !== null
                ? DateTimeImmutable::createFromInterface($row->cutoffAt)->setTimezone(new DateTimeZone('UTC'))
                : CutoffPolicy::cutoffAt($date, $cutoffRule);

            if (! CutoffPolicy::acceptsOrders($now, $cutoffAt)) {
                continue;
            }

            $accepting[] = new AcceptingServiceDay(
                serviceDate: $date,
                cutoffAt: $cutoffAt,
                orderingEndsAt: CutoffPolicy::orderingEndsAt($cutoffAt),
                cancelableUntil: $cutoffAt,
            );
        }

        return $accepting;
    }

    /**
     * その日（JST の 'Y-m-d'）がその店のお弁当の日か。受付中か（締切・行の status）は見ない（弁当屋の「今日」の画面・D-52）。
     *
     * @param  string  $date  JST の日付（'Y-m-d'）
     * @param  int  $businessWeekdayBits  kitchens.business_weekdays（0〜127）
     * @param  bool|null  $exception  その日の例外（true＝臨時営業・false＝臨時休業・無ければ null）
     * @param  CreatedServiceDay|null  $createdDay  その日の作り済みのお弁当の日（無ければ null）
     *
     * @throws InvalidArgumentException 日付の形が 'Y-m-d' でないとき・営業する曜日のビットが 0〜127 の外のとき・作り済みの日が別の日のとき
     */
    public static function isServiceDate(string $date, int $businessWeekdayBits, ?bool $exception, ?CreatedServiceDay $createdDay): bool
    {
        if ($createdDay !== null && $createdDay->serviceDate !== $date) {
            throw new InvalidArgumentException('作り済みの日が、見る日と違います。');
        }

        return self::serves($date, $businessWeekdayBits, $exception, $createdDay);
    }

    /**
     * 今日（JST）より後の最初のお弁当の日（'Y-m-d'）。締切や受付終了を過ぎた日も、行の status が OPEN でない日も含む
     * （弁当屋の「明日」・D-52。締切の後に確定の数を見るため）。日の決まりは isServiceDate と同じ。探す範囲に無ければ null。
     * $onlyDates を渡すと、その中の日だけを候補にする（掲載中でない店の、払い済みの注文がある日だけ・D-52）。
     *
     * @param  string  $today  今日（JST の 'Y-m-d'）
     * @param  int  $businessWeekdayBits  kitchens.business_weekdays（0〜127）
     * @param  array<string, bool>  $exceptions  日ごとの例外（JST の 'Y-m-d' => 営業するか）
     * @param  list<CreatedServiceDay>  $createdDays  作り済みのお弁当の日
     * @param  list<string>|null  $onlyDates  候補にする日（JST の 'Y-m-d'）。null なら全部の日
     *
     * @throws InvalidArgumentException 日付の形が 'Y-m-d' でないとき・営業する曜日のビットが 0〜127 の外のとき
     */
    public static function nextServiceDate(string $today, int $businessWeekdayBits, array $exceptions, array $createdDays, ?array $onlyDates = null): ?string
    {
        // 候補の日が時刻つきの字だと、候補が黙って外れるので断る。
        self::assertDates([...array_keys($exceptions), ...($onlyDates ?? [])]);

        $only = $onlyDates === null ? null : array_fill_keys($onlyDates, true);

        $created = [];
        foreach ($createdDays as $day) {
            $created[$day->serviceDate] = $day;
        }

        $todayStart = JstDate::startOfDay($today);

        for ($offset = 1; $offset < self::SEARCH_DAYS; $offset++) {
            $date = JstDate::dateOf($todayStart->add(new DateInterval("P{$offset}D")));

            if ($only !== null && ! isset($only[$date])) {
                continue;
            }

            if (self::serves($date, $businessWeekdayBits, $exceptions[$date] ?? null, $created[$date] ?? null)) {
                return $date;
            }
        }

        return null;
    }

    /**
     * 臨時休業の日なら違う。PAID か PENDING の注文がある日は営業するかを見ない（D-45）。行が無い日と、注文が残っていない日は営業するか（BusinessDay）で決める。
     */
    private static function serves(string $date, int $businessWeekdayBits, ?bool $exception, ?CreatedServiceDay $row): bool
    {
        // 先に決まりで日付とビットを確かめる（注文のある日でも、形の誤りを黙って通さない）
        $open = BusinessDay::isOpen($businessWeekdayBits, $exception, $date);

        if ($exception === false) {
            return false;
        }

        return $row?->hasPaidOrPendingOrders === true || $open;
    }

    /**
     * 時刻つきの字などを黙って通すと、臨時休業の日が受付中として出る（臨時営業の日が黙って外れる）ので断る。
     *
     * @param  list<string>  $dates
     *
     * @throws InvalidArgumentException 形が 'Y-m-d' でないとき
     */
    private static function assertDates(array $dates): void
    {
        foreach ($dates as $date) {
            JstDate::startOfDay($date);
        }
    }
}
