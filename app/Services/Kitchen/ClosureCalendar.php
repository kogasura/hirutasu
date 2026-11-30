<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Calendar\JpHolidays;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OutOfRangeException;

/**
 * 店の休業日の月表（設計書 §6-2 K-9・Q-04・§13-2）。
 * 休業日は祝日・臨時休業だけを行に持つ。祝日は自動では除かない（H-11）。まとめて休業日にする口を置く。
 * 店の文脈の中で呼ぶ。行は文脈の店の物だけを引く（BelongsToKitchen の scope）。
 * 日付は JST の日付（'Y-m-d'）。範囲（今日から MONTHS_AHEAD か月先の月の終わりまで）は、呼ぶ側の FormRequest が確かめる。
 * どの操作も 1 つのトランザクションで、変わったときだけ監査を 1 行書く（押し直しは行も監査も書かない）。
 */
final class ClosureCalendar
{
    /** 今月から何か月先まで開けるか */
    public const int MONTHS_AHEAD = 12;

    private const array WEEKDAYS = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];

    public function __construct(private readonly AuditLogger $audit) {}

    /** 今日（JST の 'Y-m-d'） */
    public static function today(): string
    {
        return JstDate::dateOf(CarbonImmutable::now('UTC'));
    }

    /** 開ける最初の月（今月・'Y-m'） */
    public static function firstMonth(): string
    {
        return substr(self::today(), 0, 7);
    }

    /** 開ける最後の月（MONTHS_AHEAD か月先・'Y-m'） */
    public static function lastMonth(): string
    {
        return self::shiftMonth(self::firstMonth(), self::MONTHS_AHEAD);
    }

    /** 'Y-m' の月を n か月ずらす */
    public static function shiftMonth(string $month, int $months): string
    {
        return self::firstDay($month)->modify(sprintf('%+d months', $months))->format('Y-m');
    }

    /**
     * その月の祝日（'Y-m-d' => 名前）。祝日の表に無い年なら null（分からない）。
     *
     * @return array<string, string>|null
     */
    public static function holidays(string $month): ?array
    {
        [$year, $mon] = array_map(intval(...), explode('-', $month));

        try {
            return JpHolidays::inMonth($year, $mon);
        } catch (OutOfRangeException) {
            return null;
        }
    }

    /**
     * その月の祝日のうち、今日より前でない日（'Y-m-d' の一覧）。祝日の表に無い年なら空。
     *
     * @return list<string>
     */
    public static function upcomingHolidays(string $month): array
    {
        $today = self::today();

        return array_values(array_filter(
            array_keys(self::holidays($month) ?? []),
            static fn (string $date): bool => $date >= $today,
        ));
    }

    /**
     * 月表の日ごとの行。
     *
     * @return list<array{date: string, label: string, closed: bool, holiday: string|null, businessDay: bool, past: bool}>
     */
    public function days(Kitchen $kitchen, string $month): array
    {
        $today = self::today();
        $first = self::firstDay($month);
        $last = $first->modify('last day of this month');
        $closed = array_flip(self::datesOf(
            KitchenClosure::query()->whereBetween('date', [$first->format('Y-m-d'), $last->format('Y-m-d')])->get(),
        ));
        $holidays = self::holidays($month) ?? [];
        $weekdays = BusinessWeekdays::fromBits($kitchen->business_weekdays);
        $days = [];

        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $iso = (int) $day->format('N');
            $days[] = [
                'date' => $date,
                'label' => $day->format('n月j日').'（'.self::WEEKDAYS[$iso].'）',
                'closed' => isset($closed[$date]),
                'holiday' => $holidays[$date] ?? null,
                'businessDay' => $weekdays->has($iso),
                'past' => $date < $today,
            ];
        }

        return $days;
    }

    /**
     * 1 日を休業日にする（true）か、外す（false）。変えたら true、もうその形なら何も書かずに false。
     */
    public function setClosed(KitchenAccount $actor, string $date, bool $closed): bool
    {
        return DB::transaction(function () use ($actor, $date, $closed): bool {
            $row = KitchenClosure::query()->where('date', $date)->lockForUpdate()->first();

            if ($closed) {
                if ($row !== null) {
                    return false;
                }

                $added = self::add($date);

                if ($added === null) {
                    return false;
                }

                $this->write($actor, 'kitchen.closure_added', 'kitchen_closure', $added->id, ['date' => $date]);

                return true;
            }

            if ($row === null) {
                return false;
            }

            $row->delete();
            $this->write($actor, 'kitchen.closure_removed', 'kitchen_closure', $row->id, ['date' => $date]);

            return true;
        });
    }

    /**
     * その月の祝日のうち、今日より前でなく、まだ休業日でない日を休業日にする。足した日の数を返す。
     * 1 日も足さなければ何も書かない。祝日の表に無い年は呼ぶ側が断る。
     */
    public function addHolidays(KitchenAccount $actor, string $month): int
    {
        $dates = self::upcomingHolidays($month);

        return DB::transaction(function () use ($actor, $month, $dates): int {
            if ($dates === []) {
                return 0;
            }

            $existing = self::datesOf(KitchenClosure::query()->whereIn('date', $dates)->lockForUpdate()->get());
            $count = 0;

            foreach (array_diff($dates, $existing) as $date) {
                if (self::add($date) !== null) {
                    $count++;
                }
            }

            if ($count > 0) {
                $this->write($actor, 'kitchen.closure_holidays_added', 'kitchen', $actor->kitchen_id, [
                    'month' => $month,
                    'count' => $count,
                ]);
            }

            return $count;
        });
    }

    /**
     * 休業日の行を足す。同じ日の行が同時にできていたら（一意の索引に当たる）null。
     */
    private static function add(string $date): ?KitchenClosure
    {
        $row = new KitchenClosure;
        // kitchen_id は BelongsToKitchen が文脈の店で入れる
        $row->forceFill(['date' => $date]);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $row;
    }

    /**
     * 休業日の行を 'Y-m-d' の一覧にする。
     *
     * @param  Collection<int, KitchenClosure>  $rows
     * @return list<string>
     */
    private static function datesOf(Collection $rows): array
    {
        return array_values($rows->map(static fn (KitchenClosure $row): string => JstDate::dateOf($row->date))->all());
    }

    private static function firstDay(string $month): DateTimeImmutable
    {
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $month.'-01');

        if ($first === false || $first->format('Y-m') !== $month) {
            throw new InvalidArgumentException("月の形が正しくありません: {$month}");
        }

        return $first;
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function write(KitchenAccount $actor, string $action, string $targetType, int $targetId, array $detail): void
    {
        $this->audit->write(ActorType::KitchenOwner, $actor->id, $action, $targetType, $targetId, ['detail' => $detail]);
    }
}
