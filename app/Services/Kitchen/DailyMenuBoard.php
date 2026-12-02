<?php

declare(strict_types=1);

namespace App\Services\Kitchen;

use App\Domain\Audit\ActorType;
use App\Domain\ServiceDay\CutoffPolicy;
use App\Domain\Time\JstDate;
use App\Models\DailyMenu;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * 日替わりの月表（設計書 §6-2 K-6・D-41）。行は日・列は日替わりの枠・中は品名。
 * 店の文脈の中で呼ぶ。枠と品名は文脈の店の物だけを引く（BelongsToKitchen の scope）。
 * 枠は日替わりの印の付いた品目（is_daily）だけ。消した品目は枠にしない。
 * 月は今月（JST）から 12 か月先まで。締切（前日 12:00 JST・CutoffPolicy）を過ぎた日は変えない（送られても書かない・D-51）。
 * 締切ちょうどは過ぎた側。今日より前の日も締切を過ぎているので、同じ決まりで変えない。
 */
final class DailyMenuBoard
{
    /** 今月から先へ開ける月の数 */
    private const int MONTHS_AHEAD = 12;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 今日（JST）の 'Y-m-d'。
     */
    private static function today(): string
    {
        return JstDate::dateOf(CarbonImmutable::now());
    }

    /**
     * 今月（JST）の 'Y-m'。
     */
    public static function thisMonth(): string
    {
        return substr(self::today(), 0, 7);
    }

    /**
     * 開ける月か。'Y-m' の形で、今月から 12 か月先まで。
     */
    public static function isOpenMonth(string $month): bool
    {
        if (preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            return false;
        }

        $first = self::thisMonth();

        return $month >= $first && $month <= self::shift($first, self::MONTHS_AHEAD);
    }

    /**
     * 月の表に出す物。
     *
     * @return array{
     *     slots: Collection<int, MenuItem>,
     *     days: list<array{date: string, day: int, weekday: string, locked: bool, today: bool}>,
     *     names: array<string, array<int, string>>,
     *     prev: string|null,
     *     next: string|null,
     * }
     */
    public function board(string $month): array
    {
        self::assertOpenMonth($month);

        $slots = self::slots()->get();
        $names = [];

        if ($slots->isNotEmpty()) {
            foreach (self::rowsOf($month, $slots->modelKeys()) as $row) {
                $names[$row->service_date->format('Y-m-d')][$row->menu_item_id] = $row->name;
            }
        }

        $now = CarbonImmutable::now();
        $today = JstDate::dateOf($now);
        $days = [];
        foreach (self::datesOf($month) as $date) {
            $at = CarbonImmutable::parse($date, 'UTC')->settings(['locale' => 'ja']);
            $days[] = [
                'date' => $date,
                'day' => $at->day,
                'weekday' => $at->isoFormat('dd'),
                'locked' => CutoffPolicy::hasPassed($date, $now),
                'today' => $date === $today,
            ];
        }

        $prev = self::shift($month, -1);
        $next = self::shift($month, 1);

        return [
            'slots' => $slots,
            'days' => $days,
            'names' => $names,
            'prev' => self::isOpenMonth($prev) ? $prev : null,
            'next' => self::isOpenMonth($next) ? $next : null,
        ];
    }

    /**
     * その月の品名をまとめて保存する。1 つのトランザクションで、変わった所だけを書く。
     * 空の品名は「その日は無し」で、行を消す。締切を過ぎた日は書かない（断らずに飛ばし、今と違う値の件数を返す）。
     * 何か変えたら監査を 1 行書く（metadata は月と変えた件数だけ。品名は書かない）。
     *
     * @param  array<string, array<int, string>>  $names  日（'Y-m-d'）→ 枠の id → 品名
     * @return array{changed: int, skipped: int} 変えた件数と、締切を過ぎた日で今と違うので書かなかった件数
     *
     * @throws ValidationException 開けない月のとき（送った後に月が替わったときも）と、
     *                             日替わりの枠でない品目（ほかの店の品目・消した品目を含む）を指したとき
     */
    public function saveMonth(KitchenAccount $actor, string $month, array $names): array
    {
        if (! self::isOpenMonth($month)) {
            throw ValidationException::withMessages(['month' => '月を選び直してください']);
        }

        $dates = array_flip(self::datesOf($month));
        // 締切と比べる時刻は PHP で 1 回だけ決める
        $now = CarbonImmutable::now();

        return DB::transaction(function () use ($actor, $month, $names, $dates, $now): array {
            // 枠の行の鍵を取る。同じ店の保存を 1 つずつにし、保存の間に枠を消させない
            $slotIds = [];
            foreach (self::slots()->lockForUpdate()->get() as $slot) {
                $slotIds[$slot->id] = true;
            }

            foreach ($names as $date => $cells) {
                if (! isset($dates[$date])) {
                    throw new InvalidArgumentException('その月の外の日です。');
                }

                foreach (array_keys($cells) as $slotId) {
                    if (! isset($slotIds[$slotId])) {
                        throw ValidationException::withMessages(['names' => '日替わりの枠を選び直してください']);
                    }
                }
            }

            $existing = [];
            if ($slotIds !== []) {
                foreach (self::rowsOf($month, array_keys($slotIds)) as $row) {
                    $existing[$row->service_date->format('Y-m-d').'|'.$row->menu_item_id] = $row;
                }
            }

            $changed = 0;
            $skipped = 0;

            foreach ($names as $date => $cells) {
                if (CutoffPolicy::hasPassed($date, $now)) {
                    // 書かない。黙って捨てないように、今と違う値だけを数えて知らせに使う
                    foreach ($cells as $slotId => $name) {
                        if (($existing[$date.'|'.$slotId]->name ?? '') !== $name) {
                            $skipped++;
                        }
                    }

                    continue;
                }

                foreach ($cells as $slotId => $name) {
                    if (self::write($existing[$date.'|'.$slotId] ?? null, $date, $slotId, $name)) {
                        $changed++;
                    }
                }
            }

            if ($changed > 0) {
                $this->audit->write(
                    ActorType::KitchenOwner,
                    $actor->id,
                    'daily_menu.saved',
                    'kitchen',
                    $actor->kitchen_id,
                    ['detail' => ['month' => $month, 'changed' => $changed]],
                );
            }

            return ['changed' => $changed, 'skipped' => $skipped];
        });
    }

    /**
     * 1 つのます（日 × 枠）を書く。変えたら true、同じなら何もせずに false。
     */
    private static function write(?DailyMenu $row, string $date, int $slotId, string $name): bool
    {
        if ($name === '') {
            $row?->delete();

            return $row !== null;
        }

        if ($row === null) {
            $row = new DailyMenu;
            // kitchen_id は BelongsToKitchen が文脈の店で入れる（枠の店と同じ）
            $row->forceFill(['menu_item_id' => $slotId, 'service_date' => $date, 'name' => $name]);
            $row->save();

            return true;
        }

        if ($row->name === $name) {
            return false;
        }

        $row->forceFill(['name' => $name]);
        $row->save();

        return true;
    }

    /**
     * 文脈の店の日替わりの枠（消した品目を除く）。並び順の小さい順。
     *
     * @return Builder<MenuItem>
     */
    private static function slots(): Builder
    {
        return MenuItem::query()->where('is_daily', true)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * その月の、その枠の品名の行。
     *
     * @param  list<int>|array<int, int>  $slotIds
     * @return Collection<int, DailyMenu>
     */
    private static function rowsOf(string $month, array $slotIds): Collection
    {
        $first = CarbonImmutable::parse($month.'-01', 'UTC');

        return DailyMenu::query()
            ->whereIn('menu_item_id', $slotIds)
            ->whereBetween('service_date', [$first->format('Y-m-d'), $first->endOfMonth()->format('Y-m-d')])
            ->get();
    }

    /**
     * その月の日を 'Y-m-d' で並べる。
     *
     * @return list<string>
     */
    private static function datesOf(string $month): array
    {
        $first = CarbonImmutable::parse($month.'-01', 'UTC');
        $dates = [];

        for ($day = 0; $day < $first->daysInMonth; $day++) {
            $dates[] = $first->addDays($day)->format('Y-m-d');
        }

        return $dates;
    }

    /**
     * 月を n か月ずらす（'Y-m'）。
     */
    private static function shift(string $month, int $months): string
    {
        return CarbonImmutable::parse($month.'-01', 'UTC')->addMonthsNoOverflow($months)->format('Y-m');
    }

    private static function assertOpenMonth(string $month): void
    {
        if (! self::isOpenMonth($month)) {
            throw new InvalidArgumentException('開けない月です。');
        }
    }
}
