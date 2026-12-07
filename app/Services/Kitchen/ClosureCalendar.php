<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\Calendar\JpHolidays;
use App\Domain\Kitchen\BusinessDay;
use App\Domain\Order\OrderStatus;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\Order;
use App\Models\ServiceDay;
use App\Services\Audit\AuditLogger;
use App\Services\Order\AcceptingDays;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OutOfRangeException;

/**
 * 店の日ごとの例外と月表（設計書 §6-2 K-9・Q-04・§13-2・D-63）。
 * 例外の行（kitchen_closures）は毎週の決まり（kitchens.business_weekdays）と違う日だけに持つ。is_open が false なら臨時休業、true なら臨時営業。
 * その日が営業かは BusinessDay が決める（例外があれば例外、無ければ毎週の決まり）。毎週の決まりを変えても例外の行は触らない。
 * 祝日は自動では除かない（H-11）。まとめて休みにする口を置く。
 * PAID か PENDING の注文がある日は休みにできない（D-45・M3 の計画 A-17）。営業にするのはいつでもできる（今日から）。
 * 休みにする tx は、先にその日のお弁当の日の行を FOR UPDATE してから注文を数える（ロックの順は service_days → orders・A-5）。
 * お弁当の日の行は最初の注文で作るので、tx の始めに行が無ければ、その時点では注文も無い。
 * ただし行が無い日は何もロックしない（READ COMMITTED はギャップを取らない）ので、その日の最初の注文が同時に入りうる。
 * そこで、始めに行が無かった日は、例外の行を書いた後に行を FOR UPDATE して数え直し、注文があれば書いた行を戻す。
 * 注文を作る側は、日の行を FOR UPDATE した後に、例外の行をロックを取って読み（FOR SHARE か FOR UPDATE）、臨時休業なら断る。
 * 行が無ければ毎週の決まりで決め、休みの曜日なら PAID か PENDING の注文がある日だけ受ける（D-45。臨時営業の行を消して休みに戻す tx が先に確定したとき）。
 * ロックを取らない読みは使えない。READ COMMITTED のロックを取らない読みは、まだ確定していない例外の行の変化を見ないので、
 * 数え直しの後にできた最初の注文を通してしまう。ロックを取る読みなら、休みにする tx の確定を待ってから行を見る。
 * 数え直しとはロックの向きが逆（例外の行 → 日の行と、日の行 → 例外の行）なので 1213 が出うる。そのときはどちらか 1 本が戻る。
 * 両方がそろうと、休みと PAID か PENDING の注文が同じ日に両方確定することはない。
 * 営業にする tx は例外の行しかロックしないので、注文を作る側と向きがぶつからない。
 * 店の文脈の中で呼ぶ。行は文脈の店の物だけを引く（BelongsToKitchen の scope）。
 * 日付は JST の日付（'Y-m-d'）。範囲（今日から MONTHS_AHEAD か月先の月の終わりまで・isEditable）は、呼ぶ側が確かめる。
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

    /** 開ける最後の日（最後の月の終わり・'Y-m-d'） */
    public static function lastDay(): string
    {
        return self::firstDay(self::lastMonth())->format('Y-m-t');
    }

    /**
     * 変えられる日か。'Y-m-d' の形の実在する日で、今日から lastDay までなら true。
     */
    public static function isEditable(string $date): bool
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $day !== false && $day->format('Y-m-d') === $date && $date >= self::today() && $date <= self::lastDay();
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
     * 月表の日ごとの行。weeklyOpen は毎週の決まりで営業の曜日か、exception は日ごとの例外で毎週の決まりと違うか（臨時営業か臨時休業）。
     * 例外の行があっても、決まりと同じ向きなら exception は false。hasOrders はその日に PAID か PENDING の注文があるか（休みにできない日）。
     * open はその日がお弁当の日か。例外か毎週の決まり（BusinessDay）で営業の日と、臨時休業でなく注文がある日（D-45・ServiceCalendar と同じ決まり）。
     * 注文のある日は、注文の行を 1 本の問い合わせで引く（文脈の店の注文だけ）。
     *
     * @return list<array{date: string, label: string, open: bool, weeklyOpen: bool, exception: bool, hasOrders: bool, holiday: string|null, past: bool}>
     */
    public function days(Kitchen $kitchen, string $month): array
    {
        $today = self::today();
        $first = self::firstDay($month);
        $last = $first->modify('last day of this month');
        $exceptions = self::exceptionsOf(
            KitchenClosure::query()->whereBetween('date', [$first->format('Y-m-d'), $last->format('Y-m-d')])->get(),
        );
        $withOrders = array_flip(self::datesWithLiveOrders($first->format('Y-m-d'), $last->format('Y-m-d')));
        $holidays = self::holidays($month) ?? [];
        $days = [];

        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $exception = $exceptions[$date] ?? null;
            $weeklyOpen = BusinessDay::isOpen($kitchen->business_weekdays, null, $date);
            $settled = BusinessDay::isOpen($kitchen->business_weekdays, $exception, $date);
            $hasOrders = isset($withOrders[$date]);
            $days[] = [
                'date' => $date,
                'label' => $day->format('n月j日').'（'.self::WEEKDAYS[(int) $day->format('N')].'）',
                // 臨時休業の日は注文があっても出さない。それ以外は注文があれば受付を続ける（D-45）
                'open' => $settled || ($hasOrders && $exception !== false),
                'weeklyOpen' => $weeklyOpen,
                'exception' => $settled !== $weeklyOpen,
                'hasOrders' => $hasOrders,
                'holiday' => $holidays[$date] ?? null,
                'past' => $date < $today,
            ];
        }

        return $days;
    }

    /**
     * 1 日の行（days の 1 つ）。
     *
     * @return array{date: string, label: string, open: bool, weeklyOpen: bool, exception: bool, hasOrders: bool, holiday: string|null, past: bool}
     *
     * @throws InvalidArgumentException 日付の形が 'Y-m-d' でないとき
     */
    public function day(Kitchen $kitchen, string $date): array
    {
        foreach ($this->days($kitchen, substr($date, 0, 7)) as $day) {
            if ($day['date'] === $date) {
                return $day;
            }
        }

        throw new InvalidArgumentException("日付の形が正しくありません: {$date}");
    }

    /**
     * 1 日を営業にする（true）か、休みにする（false）。変えたら true、もうその形なら何も書かずに false。
     * 結果が毎週の決まりと同じなら例外の行を消し、違えば行を入れる（行があれば is_open を書き換える）。
     *
     * @throws InvalidArgumentException 今日（JST）より前の日・日付の形が 'Y-m-d' でないとき
     * @throws ClosureRefused 休みにする日に PAID か PENDING の注文があるとき（行も監査も書かない）
     */
    public function setDay(KitchenAccount $actor, string $date, bool $open): bool
    {
        JstDate::startOfDay($date);

        if ($date < self::today()) {
            throw new InvalidArgumentException("今日より前の日は変えられません: {$date}");
        }

        return DB::transaction(function () use ($actor, $date, $open): bool {
            $bits = self::weekdayBits($actor);
            // 休みにするときは、例外の行より先に、お弁当の日の行を取る（A-5）
            $serviceDays = $open ? [] : self::lockServiceDays([$date]);
            $row = KitchenClosure::query()->where('date', $date)->lockForUpdate()->first();

            if (BusinessDay::isOpen($bits, $row?->is_open, $date) === $open) {
                return false;
            }

            if (! $open && self::datesWithOrders($serviceDays) !== []) {
                throw new ClosureRefused($date);
            }

            // 毎週の決まりに戻すなら行を消す（行が無ければ決まりのままなので、営業かは変わらず上で返っている）
            if ($row !== null && BusinessDay::isOpen($bits, null, $date) === $open) {
                $row->delete();
                $action = 'kitchen.day_exception_removed';
            } else {
                $row = self::put($row, $date, $open);

                if ($row === null) {
                    return false;
                }

                $action = $open ? 'kitchen.day_opened' : 'kitchen.day_closed';
            }

            // 始めに行が無かった日は、書いた後に数え直す。その間に注文ができていたら tx ごと戻す
            if (! $open && $serviceDays === [] && self::datesWithOrders(self::lockServiceDays([$date])) !== []) {
                throw new ClosureRefused($date);
            }

            $this->write($actor, $action, 'kitchen_closure', $row->id, ['date' => $date, 'open' => $open]);

            return true;
        });
    }

    /**
     * その月の祝日のうち、今日より前でなく、いま営業で、毎週の決まりでも営業の日を休みにする。
     * 臨時営業の日（店がその日だけ営業にした日）は上書きしない。毎週休みの曜日の祝日はもう休みなので、行を入れない（例外は決まりと違う日だけ）。
     * PAID か PENDING の注文がある日は飛ばして、残りを入れる。休みにした日の数（added）と飛ばした日の数（skipped）を返す。
     * 1 日も休みにしなければ何も書かない。祝日の表に無い年は呼ぶ側が断る。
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

            $bits = self::weekdayBits($actor);
            // 例外の行より先に、お弁当の日の行を取る（A-5）
            $serviceDays = self::lockServiceDays($dates);
            $rows = KitchenClosure::query()->whereIn('date', $dates)->lockForUpdate()->get()
                ->keyBy(static fn (KitchenClosure $row): string => JstDate::dateOf($row->date))->all();
            $withOrders = self::datesWithOrders($serviceDays);
            // 毎週の決まりで営業の日のうち、行が無いか、決まりと同じ（営業）の行が残っている日
            $todo = array_filter(
                $dates,
                static fn (string $date): bool => BusinessDay::isOpen($bits, null, $date) && (! isset($rows[$date]) || $rows[$date]->is_open),
            );
            $skipped = count(array_intersect($todo, $withOrders));
            $added = [];

            foreach (array_diff($todo, $withOrders) as $date) {
                $row = self::put($rows[$date] ?? null, $date, false);

                if ($row !== null) {
                    $added[$date] = $row;
                }
            }

            // 始めに行が無かった日は、書いた後に数え直す。その間に注文ができていたら、書いた行を戻して飛ばす
            $late = self::datesWithOrders(self::lockServiceDays(array_values(array_diff(array_keys($added), array_keys($serviceDays)))));

            foreach ($late as $date) {
                if (isset($rows[$date])) {
                    $added[$date]->forceFill(['is_open' => true])->save();
                } else {
                    $added[$date]->delete();
                }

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

        // 数え方は注文者のメニューと注文の作成と同じ（AcceptingDays）。注文は文脈の店の物だけ（BelongsToKitchen の scope）
        $ids = AcceptingDays::serviceDayIdsWithLiveOrders(Order::query(), array_values($serviceDays));

        return array_keys(array_intersect($serviceDays, $ids));
    }

    /**
     * 例外の行を入れる（無ければ）か、is_open を書き換える。同じ日の行が同時にできていたら（一意の索引に当たる）null。
     */
    private static function put(?KitchenClosure $row, string $date, bool $open): ?KitchenClosure
    {
        $row ??= new KitchenClosure;
        // kitchen_id は BelongsToKitchen が文脈の店で入れる
        $row->forceFill(['date' => $date, 'is_open' => $open]);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $row;
    }

    /**
     * 期間の日のうち、PAID か PENDING の注文がある日（'Y-m-d' の一覧・文脈の店のお弁当の日だけ）。1 本の問い合わせで引く。
     *
     * @return list<string>
     */
    private static function datesWithLiveOrders(string $from, string $to): array
    {
        // お弁当の日と注文は文脈の店の物だけ（BelongsToKitchen の scope）。注文はその日の行を指す物だけを見る
        return array_values(ServiceDay::query()
            ->whereBetween('service_date', [$from, $to])
            ->whereExists(Order::query()
                ->whereColumn('orders.service_day_id', 'service_days.id')
                ->whereIn('orders.status', [OrderStatus::Paid->value, OrderStatus::Pending->value]))
            ->get()
            ->map(static fn (ServiceDay $day): string => JstDate::dateOf($day->service_date))
            ->all());
    }

    /**
     * 例外の行を「日付（'Y-m-d'）=> 営業するか」にする。
     *
     * @param  Collection<int, KitchenClosure>  $rows
     * @return array<string, bool>
     */
    private static function exceptionsOf(Collection $rows): array
    {
        $exceptions = [];

        foreach ($rows as $row) {
            $exceptions[JstDate::dateOf($row->date)] = $row->is_open;
        }

        return $exceptions;
    }

    /**
     * 文脈の店の毎週の決まり（kitchens.business_weekdays）。tx の中で読み直す。
     */
    private static function weekdayBits(KitchenAccount $actor): int
    {
        return Kitchen::query()->whereKey($actor->kitchen_id)->firstOrFail()->business_weekdays;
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
