<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Calendar\JpHolidays;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Order\OrderStatus;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\Order;
use App\Models\ServiceDay;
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
 * PAID か PENDING の注文がある日は休業日にできない（D-45・M3 の計画 A-17）。外すのはいつでもできる。
 * 休業日にする tx は、先にその日のお弁当の日の行を FOR UPDATE してから注文を数える（ロックの順は service_days → orders・A-5）。
 * お弁当の日の行は最初の注文で作るので、tx の始めに行が無ければ、その時点では注文も無い。
 * ただし行が無い日は何もロックしない（READ COMMITTED はギャップを取らない）ので、その日の最初の注文が同時に入りうる。
 * そこで、始めに行が無かった日は、休業日の行を入れた後に行を FOR UPDATE して数え直し、注文があれば入れた行を戻す。
 * 注文を作る側は、日の行を FOR UPDATE した後に、休業日の行をロックを取って読み（FOR SHARE か FOR UPDATE）、あれば断る。
 * ロックを取らない読みは使えない。READ COMMITTED のロックを取らない読みは、まだ確定していない休業日の行を見ないので、
 * 数え直しの後にできた最初の注文を通してしまう。ロックを取る読みなら、休業日の tx の確定を待ってから行を見る。
 * 数え直しとはロックの向きが逆（休業日 → 日の行と、日の行 → 休業日）なので 1213 が出うる。そのときはどちらか 1 本が戻る。
 * 両方がそろうと、休業日と PAID か PENDING の注文が同じ日に両方確定することはない。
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
     *
     * @throws ClosureRefused 休業日にする日に PAID か PENDING の注文があるとき（行も監査も書かない）
     */
    public function setClosed(KitchenAccount $actor, string $date, bool $closed): bool
    {
        return DB::transaction(function () use ($actor, $date, $closed): bool {
            // 休業日の行より先に、お弁当の日の行を取る（A-5）
            $serviceDays = $closed ? self::lockServiceDays([$date]) : [];
            $row = KitchenClosure::query()->where('date', $date)->lockForUpdate()->first();

            if ($closed) {
                if ($row !== null) {
                    return false;
                }

                if (self::datesWithOrders($serviceDays) !== []) {
                    throw new ClosureRefused($date);
                }

                $added = self::add($date);

                if ($added === null) {
                    return false;
                }

                // 始めに行が無かった日は、入れた後に数え直す。その間に注文ができていたら tx ごと戻す
                if ($serviceDays === [] && self::datesWithOrders(self::lockServiceDays([$date])) !== []) {
                    throw new ClosureRefused($date);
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
     * その月の祝日のうち、今日より前でなく、まだ休業日でない日を休業日にする。
     * PAID か PENDING の注文がある日は飛ばして、残りを入れる。足した日の数（added）と飛ばした日の数（skipped）を返す。
     * 1 日も足さなければ何も書かない。祝日の表に無い年は呼ぶ側が断る。
     *
     * @return array{added: int, skipped: int}
     */
    public function addHolidays(KitchenAccount $actor, string $month): array
    {
        $dates = self::upcomingHolidays($month);

        return DB::transaction(function () use ($actor, $month, $dates): array {
            if ($dates === []) {
                return ['added' => 0, 'skipped' => 0];
            }

            // 休業日の行より先に、お弁当の日の行を取る（A-5）
            $serviceDays = self::lockServiceDays($dates);
            $existing = self::datesOf(KitchenClosure::query()->whereIn('date', $dates)->lockForUpdate()->get());
            $withOrders = self::datesWithOrders($serviceDays);
            $todo = array_diff($dates, $existing);
            $skipped = count(array_intersect($todo, $withOrders));
            $added = [];

            foreach (array_diff($todo, $withOrders) as $date) {
                $row = self::add($date);

                if ($row !== null) {
                    $added[$date] = $row;
                }
            }

            // 始めに行が無かった日は、入れた後に数え直す。その間に注文ができていたら、入れた行を消して飛ばす
            $late = self::datesWithOrders(self::lockServiceDays(array_values(array_diff(array_keys($added), array_keys($serviceDays)))));

            foreach ($late as $date) {
                $added[$date]->delete();
                unset($added[$date]);
                $skipped++;
            }

            $count = count($added);

            if ($count > 0) {
                $this->write($actor, 'kitchen.closure_holidays_added', 'kitchen', $actor->kitchen_id, [
                    'month' => $month,
                    'count' => $count,
                ]);
            }

            return ['added' => $count, 'skipped' => $skipped];
        });
    }

    /**
     * その日々のお弁当の日の行を FOR UPDATE で取る（文脈の店の行だけ）。行が無い日は入らない。
     *
     * @param  list<string>  $dates  JST の日付（'Y-m-d'）
     * @return array<string, int> 日付 => お弁当の日の id
     */
    private static function lockServiceDays(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $ids = [];

        foreach (ServiceDay::query()->whereIn('service_date', $dates)->orderBy('service_date')->lockForUpdate()->get() as $day) {
            $ids[JstDate::dateOf($day->service_date)] = $day->id;
        }

        return $ids;
    }

    /**
     * お弁当の日のうち、PAID か PENDING の注文がある日（文脈の店の注文だけを数える）。
     *
     * @param  array<string, int>  $serviceDays  日付 => お弁当の日の id
     * @return list<string> 日付（'Y-m-d'）
     */
    private static function datesWithOrders(array $serviceDays): array
    {
        if ($serviceDays === []) {
            return [];
        }

        $ids = Order::query()
            ->whereIn('service_day_id', $serviceDays)
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Pending->value])
            ->distinct()
            ->get(['service_day_id'])
            ->map(static fn (Order $order): int => $order->service_day_id)
            ->all();

        return array_keys(array_intersect($serviceDays, $ids));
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
