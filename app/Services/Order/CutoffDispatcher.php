<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Domain\Geo\Prefecture;
use App\Domain\Order\OrderStatus;
use App\Domain\ServiceDay\DispatchWindow;
use App\Domain\ServiceDay\ServiceCalendar;
use App\Domain\ServiceDay\ServiceDayStatus;
use App\Domain\Time\JstDate;
use App\Domain\Time\JstLabel;
use App\Mail\Kitchen\DayOrdersMail;
use App\Models\Kitchen;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Scopes\KitchenScope;
use App\Models\ServiceDay;
use App\Services\Audit\AuditLogger;
use App\Support\Alert;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * 締めと発注の知らせ（設計書 §6-4 S-1・§12-2・K-14）。hirutasu:cutoff が 1 分ごとに呼ぶ。
 *
 * 候補は「OPEN・締切が今以前・お弁当の日が今日（JST）以降・dispatches の行が無い」日。遅れても次の回が拾う（OrderSweeper と同じ形）。
 * 日ごとに 1 つの tx で、日の行を FOR UPDATE で読み直し、握った後の status・締切・dispatches の有無と PENDING の有無を DispatchWindow に渡す。
 * - Wait: 何もしない（次の回がまた見る）。
 * - TooLate: dispatches に TOO_LATE を書き、日は OPEN のまま残す。tx の後でアラートを 1 回だけ出す（次の回からは候補に入らない）。
 * - Close: OPEN→CLOSED にし、PAID の注文を読み、dispatches に UNKNOWN（数える注文が無ければ SKIPPED）を書き、監査を書く。
 *   締めと試した印を同じ tx にするので、「締めただけで送っていない」状態は残らない。締めた後に届いた支払いは、
 *   PaymentRecorder が day_not_open で取り消して仮押さえを解く（確定済みなら返金する・D-116）。
 * UNKNOWN の日は、tx の外で発注の知らせを 1 通だけ同期で送る（sendNow・キューに任せない・§9-7）。宛先は店の notify_email の 1 つ。
 * 運営の宛先（OPERATOR_NOTIFY_EMAIL）があれば BCC で同じ物を送る。
 * - 送れた: UNKNOWN を条件に SENT と dispatched_at を書き、日を CLOSED→DISPATCHED にする（同じ tx・監査）。
 * - 送れなかった: UNKNOWN を条件に FAILED にし、アラートを出す。自動では送り直さない（§6-4 の柵 7）。
 * UNKNOWN のまま 15 分を過ぎた行（送る途中で止まった）は、条件付きで FAILED にしてアラートを 1 回だけ出す。届いているかもしれないので送り直さない。
 *
 * 見本の注文（stripe_account_id が SAMPLE_STRIPE_ACCOUNT・D-70）は数えない。外した件数は監査に残す。
 * メール・監査・ログ・アラートに注文者の情報・金額・決済の ID・宛先を出さない。
 * 送る間は 0.6 秒以上空ける（Resend の件数の上限・既定は毎秒 2 件。超えると 429 で送れず、自動では送り直さないため）。
 * 50 件ずつ、締切の古い順に引く。打ち切りの時刻を過ぎたら次の日を始めない。1 日の失敗で全体を止めない。
 */
#[UnscopedAccess(reason: '締めは店の文脈を張らず、全部の店の締切を過ぎたお弁当の日を引き、行の kitchen_id で絞る（§6-4 S-1・§11-2 の 3）')]
final class CutoffDispatcher
{
    /** 見本の注文の印（KitchenShowcaseOrdersSeeder と同じ値・D-70） */
    public const string SAMPLE_STRIPE_ACCOUNT = 'acct_hirutasu_sample';

    /** 1 回に引く日の数 */
    private const int BATCH = 50;

    /** UNKNOWN のまま、これだけ過ぎたら送る途中で止まったとみなす（分） */
    private const int STALE_MINUTES = 15;

    /** DATETIME(6) に書く形 */
    private const string FORMAT = 'Y-m-d H:i:s.u';

    private const string UNKNOWN = 'UNKNOWN';

    private const string SENT = 'SENT';

    private const string FAILED = 'FAILED';

    private const string SKIPPED = 'SKIPPED';

    private const string TOO_LATE = 'TOO_LATE';

    /** 送る間に空ける時（マイクロ秒）。Resend の既定の上限（毎秒 2 件）を超えないため */
    private const int SEND_GAP_MICROSECONDS = 600_000;

    /** この回で前に送り始めた時刻 */
    private ?CarbonImmutable $lastSendAt = null;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * 締めと発注の知らせを 1 回まわす。
     *
     * @param  CarbonImmutable  $now  今の時刻（PHP で決めて渡す。SQL の NOW() を使わない）
     * @param  CarbonImmutable  $deadline  打ち切りの時刻。過ぎたら次の日を始めない（始めた日は途中で止めない）
     * @return array{closed: int, sent: int, skipped: int, failed: int, waiting: int, tooLate: int, stale: int, aborted: bool}
     */
    public function run(CarbonImmutable $now, CarbonImmutable $deadline): array
    {
        $result = ['closed' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'waiting' => 0, 'tooLate' => 0, 'stale' => 0, 'aborted' => false];
        $this->lastSendAt = null;
        $result['stale'] = $this->failStale($now);

        foreach ($this->due($now) as $day) {
            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                $result['aborted'] = true;

                return $result;
            }

            try {
                $outcome = $this->settle($day->id, $day->kitchen_id, $now);
            } catch (Throwable $e) {
                report($e);
                $result['failed']++;

                continue;
            }

            if ($outcome === null) {
                continue;
            }

            if (in_array($outcome, ['sent', 'skipped', 'failed'], true)) {
                $result['closed']++;
            }

            $result[$outcome]++;
        }

        return $result;
    }

    /**
     * 1 日を判定して、締めて送る。
     *
     * @return 'sent'|'skipped'|'failed'|'waiting'|'tooLate'|null null は、握ったときにはもう候補でなかった
     */
    private function settle(int $dayId, int $kitchenId, CarbonImmutable $now): ?string
    {
        $closed = DB::transaction(fn (): ?array => $this->close($dayId, $kitchenId, $now));

        if ($closed === null) {
            return null;
        }

        if ($closed['decision'] === DispatchWindow::Wait) {
            return 'waiting';
        }

        if ($closed['decision'] === DispatchWindow::TooLate) {
            Alert::send(
                "発注の知らせを自動で送れる時を過ぎました（店 {$kitchenId}・{$closed['date']}）",
                "店 {$kitchenId} の {$closed['date']} 分は、締切の後に自動で締められないまま、自動で送ってよい時（締切から 12 時間・お弁当の日の正午）を過ぎました。"
                .'お弁当の日は締めずに（OPEN のまま）残し、発注の知らせは送っていません。店の画面の数を確かめ、店へ伝えてください。'
                .'この日の注文の代金は自動では確定されません（仮押さえは期限で解けます）。届けるなら、Stripe のダッシュボードで期限までに確定してください。',
            );

            return 'tooLate';
        }

        if ($closed['orders']->isEmpty()) {
            return 'skipped';
        }

        return $this->send($dayId, $kitchenId, $closed['date'], $closed['orders'], $now) ? 'sent' : 'failed';
    }

    /**
     * 日の行を握って判定し、締めるなら CLOSED と試した印と監査を書く（tx の中で呼ぶ）。
     *
     * @return array{decision: DispatchWindow, date: string, orders: Collection<int, Order>}|null null は、もう OPEN でないか、もう印がある
     */
    private function close(int $dayId, int $kitchenId, CarbonImmutable $now): ?array
    {
        $day = ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->whereKey($dayId)
            ->where('kitchen_id', $kitchenId)
            ->lockForUpdate()
            ->first();

        if ($day === null
            || ! $day->status->canAdvanceTo(ServiceDayStatus::Closed)
            || self::dispatches($kitchenId)->where('service_day_id', $dayId)->exists()) {
            return null;
        }

        $date = JstDate::dateOf($day->service_date);
        $hasPending = self::orders($kitchenId)->where('service_day_id', $dayId)->where('status', OrderStatus::Pending->value)->exists();
        $decision = DispatchWindow::decide($date, $day->cutoff_at, $now, $hasPending);
        $none = new Collection;

        if ($decision === DispatchWindow::Wait) {
            return ['decision' => $decision, 'date' => $date, 'orders' => $none];
        }

        if ($decision === DispatchWindow::TooLate) {
            $this->mark($dayId, $kitchenId, self::TOO_LATE, $now);

            return ['decision' => $decision, 'date' => $date, 'orders' => $none];
        }

        StateWrites::run(fn (): bool => $day->forceFill(['status' => ServiceDayStatus::Closed])->save());

        $paid = self::orders($kitchenId)
            ->where('service_day_id', $dayId)
            ->where('status', OrderStatus::Paid->value)
            ->with('lines')
            ->orderBy('site_id')
            ->orderBy('receipt_no')
            ->get();
        $orders = $paid->filter(static fn (Order $order): bool => $order->stripe_account_id !== self::SAMPLE_STRIPE_ACCOUNT)->values();

        $this->mark($dayId, $kitchenId, $orders->isEmpty() ? self::SKIPPED : self::UNKNOWN, $now);
        $this->audit->write(ActorType::Cron, null, 'service_day.closed', 'service_day', $dayId, [
            'detail' => [
                'orders' => $orders->count(),
                'meals' => self::meals($orders),
                'sampleOrders' => $paid->count() - $orders->count(),
            ],
        ]);

        return ['decision' => $decision, 'date' => $date, 'orders' => $orders];
    }

    /**
     * 発注の知らせを tx の外で 1 通だけ送り、結果を書く。
     *
     * @param  Collection<int, Order>  $orders  数える PAID の注文（現場の id・受取番号の順）
     * @return bool 送れたら true
     */
    private function send(int $dayId, int $kitchenId, string $date, Collection $orders, CarbonImmutable $now): bool
    {
        $this->keepGap();

        try {
            $kitchen = Kitchen::query()->withTrashed()->whereKey($kitchenId)->firstOrFail();
            $pending = Mail::to($kitchen->notify_email);
            $operator = config('hirutasu.operator_notify_email');

            if (is_string($operator) && $operator !== '') {
                $pending->bcc($operator);
            }

            $pending->sendNow(self::compose($kitchen, $date, $orders, $now));
        } catch (Throwable $e) {
            // 例外の文には宛先が入ることがあるので、種類だけを残す
            Log::critical('発注の知らせを送れませんでした。', ['service_day_id' => $dayId, 'kitchen_id' => $kitchenId, 'exception' => $e::class]);
            self::dispatches($kitchenId)->where('service_day_id', $dayId)->where('mail_status', self::UNKNOWN)
                ->update(['mail_status' => self::FAILED, 'updated_at' => CarbonImmutable::now('UTC')->format(self::FORMAT)]);
            Alert::send(
                "発注の知らせを送れませんでした（店 {$kitchenId}・{$date}）",
                "店 {$kitchenId} の {$date} 分（{$orders->count()} 件・".self::meals($orders).' 食）の発注の知らせを送れませんでした。'
                .'お弁当の日は締めてあります（CLOSED）。自動では送り直しません。店の画面の数を、店へ電話などで伝えてください。',
            );

            return false;
        }

        DB::transaction(function () use ($dayId, $kitchenId): void {
            $day = ServiceDay::query()
                ->withoutGlobalScope(KitchenScope::class)
                ->whereKey($dayId)
                ->where('kitchen_id', $kitchenId)
                ->lockForUpdate()
                ->first();
            $sentAt = CarbonImmutable::now('UTC')->format(self::FORMAT);
            $affected = self::dispatches($kitchenId)->where('service_day_id', $dayId)->where('mail_status', self::UNKNOWN)
                ->update(['mail_status' => self::SENT, 'dispatched_at' => $sentAt, 'updated_at' => $sentAt]);

            if ($affected !== 1 || $day === null || ! $day->status->canAdvanceTo(ServiceDayStatus::Dispatched)) {
                return;
            }

            StateWrites::run(fn (): bool => $day->forceFill(['status' => ServiceDayStatus::Dispatched])->save());
            $this->audit->write(ActorType::Cron, null, 'service_day.dispatched', 'service_day', $dayId);
        });

        return true;
    }

    /**
     * 前に送り始めてから 0.6 秒たっていなければ、足りない分だけ待つ。送り始めの時刻を覚える。
     */
    private function keepGap(): void
    {
        if ($this->lastSendAt !== null) {
            $elapsed = (int) $this->lastSendAt->diffInMicroseconds(CarbonImmutable::now());
            // 時計が戻っても待ちすぎない
            $wait = min(self::SEND_GAP_MICROSECONDS, self::SEND_GAP_MICROSECONDS - $elapsed);

            if ($wait > 0) {
                Sleep::usleep($wait);
            }
        }

        $this->lastSendAt = CarbonImmutable::now();
    }

    /**
     * 発注の知らせの中身を作る。現場は注文の時の控え（snapshot）から出す。品目は品名ごとに足し、数の多い順に並べる。
     *
     * @param  Collection<int, Order>  $orders
     */
    private static function compose(Kitchen $kitchen, string $date, Collection $orders, CarbonImmutable $now): DayOrdersMail
    {
        $sites = [];
        $items = [];

        foreach ($orders as $order) {
            $lines = array_values($order->lines->sortBy('id')->map(static fn (OrderLine $line): array => [
                'name' => $line->name,
                'quantity' => $line->quantity,
            ])->all());
            $before = $sites[$order->site_id] ?? null;

            $sites[$order->site_id] = [
                'name' => $order->site_name_snapshot,
                'address' => Prefecture::name($order->site_prefecture_snapshot).$order->site_address_snapshot,
                'total' => ($before['total'] ?? 0) + array_sum(array_column($lines, 'quantity')),
                // PAID の注文は受取番号を持つ（表の CHECK）
                'orders' => [...($before['orders'] ?? []), ['receiptNumber' => (string) $order->receiptNumber(), 'lines' => $lines]],
            ];

            foreach ($lines as $line) {
                $items[$line['name']] = ($items[$line['name']] ?? 0) + $line['quantity'];
            }
        }

        // 数の多い順（同じ数は最初に出た順）
        arsort($items);

        return new DayOrdersMail(
            kitchenName: $kitchen->name,
            serviceDate: JstLabel::shortDate($date),
            total: array_sum($items),
            items: array_map(static fn (int|string $name, int $quantity): array => ['name' => (string) $name, 'quantity' => $quantity], array_keys($items), array_values($items)),
            sites: array_values($sites),
            kitchenUrl: self::kitchenUrl($kitchen, $date, $now),
        );
    }

    /**
     * 店の画面のリンク。お弁当の日が今日なら「今日」、次のお弁当の日なら「明日」、どちらでもなければ「今日」。
     */
    private static function kitchenUrl(Kitchen $kitchen, string $date, CarbonImmutable $now): string
    {
        $today = JstDate::dateOf($now);

        if ($date === $today) {
            return route('kitchen.home');
        }

        $days = AcceptingDays::of($kitchen, $now);
        $next = ServiceCalendar::nextServiceDate($today, $kitchen->business_weekdays, $days['exceptions'], array_values($days['created']));

        return route($next === $date ? 'kitchen.tomorrow' : 'kitchen.home');
    }

    /**
     * UNKNOWN のまま 15 分を過ぎた行を、条件付きで FAILED にし、変えた行ごとにアラートを 1 回だけ出す。
     *
     * @return int FAILED にした行の数
     */
    private function failStale(CarbonImmutable $now): int
    {
        $rows = DB::table('dispatches')
            ->join('service_days', function ($join): void {
                $join->on('service_days.id', '=', 'dispatches.service_day_id')->on('service_days.kitchen_id', '=', 'dispatches.kitchen_id');
            })
            ->where('dispatches.mail_status', self::UNKNOWN)
            ->where('dispatches.attempted_at', '<=', $now->utc()->subMinutes(self::STALE_MINUTES)->format(self::FORMAT))
            ->orderBy('dispatches.id')
            ->limit(self::BATCH)
            ->get(['dispatches.service_day_id', 'dispatches.kitchen_id', 'service_days.service_date']);
        $failed = 0;

        foreach ($rows as $row) {
            $kitchenId = is_numeric($row->kitchen_id) ? (int) $row->kitchen_id : 0;
            $dayId = is_numeric($row->service_day_id) ? (int) $row->service_day_id : 0;
            $date = is_string($row->service_date) ? $row->service_date : '';

            $affected = self::dispatches($kitchenId)->where('service_day_id', $dayId)->where('mail_status', self::UNKNOWN)
                ->update(['mail_status' => self::FAILED, 'updated_at' => CarbonImmutable::now('UTC')->format(self::FORMAT)]);

            if ($affected !== 1) {
                continue;
            }

            $failed++;
            Alert::send(
                "発注の知らせが送れたか分かりません（店 {$kitchenId}・{$date}）",
                "店 {$kitchenId} の {$date} 分の発注の知らせは、送る途中で止まったまま ".self::STALE_MINUTES.' 分を過ぎたので、送れなかった（FAILED）としました。'
                .'届いているかもしれません。自動では送り直しません。店に届いたかを確かめ、届いていなければ店の画面の数を伝えてください。',
            );
        }

        return $failed;
    }

    /**
     * 試した印を 1 行書く。service_day_id の一意の索引が二重を防ぐ。
     */
    private function mark(int $dayId, int $kitchenId, string $status, CarbonImmutable $now): void
    {
        $at = $now->utc()->format(self::FORMAT);

        DB::table('dispatches')->insert([
            'service_day_id' => $dayId,
            'kitchen_id' => $kitchenId,
            'mail_status' => $status,
            'attempted_at' => $at,
            'dispatched_at' => null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /**
     * 締切を過ぎた候補の日（締切の古い順）。
     *
     * @return array<int, ServiceDay>
     */
    private function due(CarbonImmutable $now): array
    {
        return ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('status', ServiceDayStatus::Open->value)
            ->where('cutoff_at', '<=', $now->utc()->format(self::FORMAT))
            ->where('service_date', '>=', JstDate::dateOf($now))
            ->whereNotExists(fn (QueryBuilder $query): QueryBuilder => $query
                ->selectRaw('1')
                ->from('dispatches')
                ->whereColumn('dispatches.service_day_id', 'service_days.id')
                ->whereColumn('dispatches.kitchen_id', 'service_days.kitchen_id'))
            ->orderBy('cutoff_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get(['id', 'kitchen_id'])
            ->all();
    }

    /**
     * @param  Collection<int, Order>  $orders
     */
    private static function meals(Collection $orders): int
    {
        $meals = 0;

        foreach ($orders as $order) {
            foreach ($order->lines as $line) {
                $meals += $line->quantity;
            }
        }

        return $meals;
    }

    /**
     * 店で絞った dispatches の問い合わせ（素の SQL には店の条件を必ず入れる・P-10）。
     */
    private static function dispatches(int $kitchenId): QueryBuilder
    {
        return DB::table('dispatches')->where('kitchen_id', $kitchenId);
    }

    /**
     * @return Builder<Order>
     */
    private static function orders(int $kitchenId): Builder
    {
        return Order::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $kitchenId);
    }
}
