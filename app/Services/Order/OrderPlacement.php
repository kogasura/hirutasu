<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\BusinessDay;
use App\Domain\Menu\DailyLimit;
use App\Domain\Menu\TaxCategory;
use App\Domain\Order\ChargeableAmount;
use App\Domain\Order\CheckoutWindow;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\SalePrice;
use App\Domain\Order\TaxRates;
use App\Domain\ServiceDay\AcceptingServiceDay;
use App\Domain\ServiceDay\CutoffPolicy;
use App\Domain\ServiceDay\ServiceDayStatus;
use App\Models\Kitchen;
use App\Models\KitchenClosure;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\ServiceDay;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Audit\AuditLogger;
use App\Services\Ops\KitchenDirectory;
use App\Support\Crypto\Tokens;
use App\Support\Database\UnscopedAccess;
use App\Support\StateWrites;
use App\Support\Stripe\Exceptions\StripeRequestFailed;
use App\Support\Stripe\StripeGateway;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * 注文者の注文を作り、決済画面を作る（G-2・設計書 §6-3・§6-5・§12-1・M3 の計画 PR-8・A-1・A-5・A-10）。
 * 店と現場は QR の行から決める。入力の日付は、その店の受付中の日と照らすだけで、お弁当の日の id は受けない。
 *
 * 順（§12-1・Stripe を呼んでいる間に tx を持たない）:
 * 1. tx の前: Stripe の 3 つの env がそろっているか（A-10）→ その日が受付中か（AcceptingDays・メニューと同じ判定）→
 *    選んだ品目がその店のその日に頼める物か（ロックを取らない読み。誤りやでたらめの品目で日の行を作らない。tx1 でも確かめ直す）→
 *    合計の金額が受ける範囲か（ChargeableAmount・Stripe の JPY の限度。tx1 でも確かめ直す）→
 *    お弁当の日の行がまだ無ければ 1 文で作る（INSERT … ON DUPLICATE KEY UPDATE id = id・A-1。
 *    INSERT IGNORE・firstOrCreate は共有ロックから上げる形でデッドロックしうるので使わない）。締切は店の決まりでの CutoffPolicy の値を焼き込む（D-67）。
 *    決まりは、店の行を FOR SHARE で読み直した物（締切の保存と重なっても、保存の後に前の決まりの行を作らない・C-4）。
 * 2. tx1: 最初の文でお弁当の日の行を FOR UPDATE（A-5）→ 受付終了の前か・OPEN か（行の締切と status が正）→
 *    臨時休業の日でないか（日ごとの例外の行を FOR SHARE で読む。ロックを取らない読みは確定前の休みを見ないので使わない。
 *    休みにする側の数え直し〔ClosureCalendar〕とロックの向きが逆なので 1213 が出うる。そのときはどちらか 1 本が戻る。
 *    作る側が戻ったら tx1 を 1 回だけやり直す〔外への副作用が無いので安全。休みが先に確定していれば、2 回目は休みを見て断る〕。
 *    やり直しても 1213・ロック待ちの切れ〔1205。待ちが長いのでやり直さない〕なら BUSY で断る〔注文の行は残らない〕）→
 *    QR・現場・店・売り手の版がまだ有効か →
 *    例外の行が無い日は、毎週の決まりで営業する日か、PAID か PENDING の注文がある日か（D-45。臨時営業の行を消して休みに戻す tx が先に確定したら、ここで断る）→
 *    上限のある品目は、その日の残り（DailyLimitCounts・D-65）より多く頼んでいないか（1 つでも多ければ全部断る）→
 *    明細を写す（品名・店の価格・売値・区分・率）→ 合計の金額が受ける範囲か →
 *    PENDING（期限＝今＋10 分・CheckoutWindow）・売り手の版・Stripe のアカウント・livemode・完了画面のトークンのハッシュ。
 * 3. tx の外: 決済画面を作る（expires_at＝期限＋21 分・カードだけ・冪等キーと metadata の app・env は StripeGateway が付ける）。
 * 4. tx2: 決済画面の ID を書く。作れなければ PENDING を条件に EXPIRED にし、監査を 1 行（GUEST・A-16）。
 *
 * 断るときは OrderRefused を投げる（どれもお金は動いていない）。tx1 で断ったときは注文の行を残さない。
 * 時刻は tx1 で行を握った後に取り直す（ロックを待った分だけ遅れても、受付終了を過ぎた注文を作らない）。
 * ログと監査に PII と決済の ID を出さない。
 */
#[UnscopedAccess(reason: '公開の経路は店の文脈を張らず、QR の行から決まった店の id で絞って引く（§11-2 の 3・計画 A-4）')]
final class OrderPlacement
{
    /** tx1 を試す回数（1213 のときだけ、もう 1 回） */
    private const int TX1_ATTEMPTS = 2;

    /** MySQL のデッドロック（MySQL が tx を丸ごと戻す） */
    private const int DEADLOCK = 1213;

    /** MySQL のロック待ちの切れ */
    private const int LOCK_WAIT_TIMEOUT = 1205;

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly AuditLogger $audit,
        private readonly Tokens $tokens,
    ) {}

    /**
     * 注文を作り、決済画面の URL を返す。
     *
     * @param  SiteQr  $qr  入口（GuestAccess）で開けると決まった QR
     * @param  Kitchen  $kitchen  その QR の店（入口で引いた行）
     * @param  Site  $site  その QR の現場（入口で引いた行。tx の前の金額の見積りに加算額を使う。tx1 で引き直す）
     * @param  string  $serviceDate  お弁当の日（JST の 'Y-m-d'・形は OrderRequest が確かめた）
     * @param  array<int, int>  $quantities  品目の id => 数（1〜99・1〜20 種類は OrderRequest が確かめた）
     * @param  string  $consentVersion  出した承諾の文の版
     * @param  string  $cancelUrl  決済画面で取りやめたときの戻り先（メニュー）
     *
     * @throws OrderRefused
     */
    public function place(SiteQr $qr, Kitchen $kitchen, Site $site, string $serviceDate, array $quantities, string $consentVersion, string $cancelUrl): string
    {
        if (! $this->stripe->isConfigured()) {
            throw OrderRefused::because(OrderRefused::UNAVAILABLE, $serviceDate);
        }

        $this->prepareServiceDay($kitchen, $site, $serviceDate, $quantities);

        $accessToken = Tokens::generate();
        $placed = $this->runTx1(fn (): array => $this->createPending($qr, $serviceDate, $quantities, $consentVersion, $accessToken), $serviceDate);
        $order = $placed['order'];

        try {
            $session = $this->stripe->createCheckoutSession(
                $order->id,
                $placed['lineItems'],
                [
                    'kitchen_id' => (string) $order->kitchen_id,
                    'site_id' => (string) $order->site_id,
                    'service_date' => $serviceDate,
                ],
                CheckoutWindow::stripeExpiresAt($order->hold_expires_at),
                route('public.guest.order', ['token' => $accessToken]),
                $cancelUrl,
            );
        } catch (StripeRequestFailed $e) {
            $this->expire($order->id, $e);

            throw OrderRefused::because(OrderRefused::CHECKOUT_FAILED, $serviceDate);
        }

        DB::transaction(fn (): int => self::orders()
            ->whereKey($order->id)
            ->whereNull('checkout_session_id')
            ->update(['checkout_session_id' => $session->id]));

        return $session->url;
    }

    /**
     * tx1 を回す。1213（デッドロック）で戻ったら 1 回だけやり直す。やり直しても戻ったときと 1205（ロック待ちの切れ）は BUSY で断る。
     * 戻った tx は MySQL が丸ごと戻すので、注文の行は残らない。
     *
     * @param  Closure(): array{order: Order, lineItems: list<array{name: string, unit_amount: int, quantity: int}>}  $tx1
     * @return array{order: Order, lineItems: list<array{name: string, unit_amount: int, quantity: int}>}
     *
     * @throws OrderRefused
     */
    private function runTx1(Closure $tx1, string $serviceDate): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($tx1);
            } catch (PDOException $e) {
                $code = self::lockConflictCode($e);

                if ($code === null) {
                    throw $e;
                }

                if ($code === self::DEADLOCK && $attempt < self::TX1_ATTEMPTS) {
                    continue;
                }

                Log::warning('ロックの取り合いで、注文を作れませんでした。', ['error_code' => $code, 'attempts' => $attempt]);

                throw OrderRefused::because(OrderRefused::BUSY, $serviceDate);
            }
        }
    }

    /**
     * ロックの取り合いの MySQL の番号（1213・1205）。ほかの誤りなら null。
     * 外側に tx がある（試験の RefreshDatabase）と、Laravel は元の QueryException を DeadlockException で包むので、包みの中も見る。
     */
    private static function lockConflictCode(PDOException $e): ?int
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $code = $current instanceof PDOException ? ($current->errorInfo[1] ?? null) : null;

            if ($code === self::DEADLOCK || $code === self::LOCK_WAIT_TIMEOUT) {
                return $code;
            }
        }

        return null;
    }

    /**
     * tx の前: その日が受付中か・選んだ品目がその日に頼めるか・合計の金額が受ける範囲かを見て、お弁当の日の行がまだ無ければ 1 文で作る（A-1）。
     *
     * @param  array<int, int>  $quantities
     *
     * @throws OrderRefused 受付中の日でないとき・頼めない品目があるとき・金額が範囲の外のとき（どれも行を作らない）
     */
    private function prepareServiceDay(Kitchen $kitchen, Site $site, string $serviceDate, array $quantities): void
    {
        $now = CarbonImmutable::now('UTC');
        $kitchenId = $kitchen->id;
        $cutoffRule = $kitchen->cutoffRule();
        ['accepting' => $accepting, 'created' => $created] = AcceptingDays::of($kitchen, $now);

        if (! array_any($accepting, fn (AcceptingServiceDay $day): bool => $day->serviceDate === $serviceDate)) {
            throw self::refusal($serviceDate, $created[$serviceDate]->cutoffAt ?? CutoffPolicy::cutoffAt($serviceDate, $cutoffRule), $now);
        }

        // 品目の誤りやでたらめの id・範囲の外の金額で、注文の無い日の行を作らない（行がある日は ServiceCalendar が曜日を見ずに受付中とする）。
        // 品目ごとの 1 日の上限の断り（D-65）は tx1 の中なので、注文の無い日の行が残りうる（受付中と決まった日なので害は無い）
        self::assertChargeable(self::lines($this->orderableItems($kitchenId, $serviceDate, $quantities), $site, $serviceDate, $quantities), $serviceDate);

        if (isset($created[$serviceDate])) {
            return;
        }

        // 同じ日の最初の注文が重なっても、行は 1 つ（一意 (kitchen_id, service_date)）。status は表の既定の OPEN
        // 締切は、店の行を FOR SHARE で読み直した決まりで焼き込む（D-67・C-4）。締切の保存（KitchenCutoff::save）は店の行 → お弁当の日の行の順に握るので、
        // 保存が先なら確定を待って新しい決まりで作り、こちらが先なら保存がこの行も焼き直す（要求の頭で読んだ前の決まりの行を、保存の後に残さない）
        // ロックの取り合い（1213・1205）は tx1 と同じく BUSY で断る（行は戻り、お金は動いていない）
        $stamp = $now->format('Y-m-d H:i:s.u');
        try {
            DB::transaction(function () use ($kitchenId, $serviceDate, $cutoffRule, $stamp): void {
                $rule = Kitchen::query()->whereKey($kitchenId)->lock('for share')->first()?->cutoffRule() ?? $cutoffRule;
                DB::statement(
                    'INSERT INTO service_days (kitchen_id, service_date, cutoff_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?) '
                    .'ON DUPLICATE KEY UPDATE id = id',
                    [$kitchenId, $serviceDate, CutoffPolicy::cutoffAt($serviceDate, $rule)->format('Y-m-d H:i:s.u'), $stamp, $stamp],
                );
            });
        } catch (PDOException $e) {
            $code = self::lockConflictCode($e) ?? throw $e;
            Log::warning('ロックの取り合いで、お弁当の日の行を作れませんでした。', ['error_code' => $code]);

            throw OrderRefused::because(OrderRefused::BUSY, $serviceDate);
        }
    }

    /**
     * tx1: お弁当の日の行を握ってから確かめ、PENDING の注文と明細を作る。
     *
     * @param  array<int, int>  $quantities
     * @return array{order: Order, lineItems: list<array{name: string, unit_amount: int, quantity: int}>}
     *
     * @throws OrderRefused
     */
    private function createPending(SiteQr $qr, string $serviceDate, array $quantities, string $consentVersion, string $accessToken): array
    {
        // tx の最初の文（A-5）。これより前に SELECT を置かない
        $day = ServiceDay::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $qr->kitchen_id)
            ->where('service_date', $serviceDate)
            ->lockForUpdate()
            ->first()
            ?? throw OrderRefused::because(OrderRefused::NOT_ACCEPTING, $serviceDate);

        $now = CarbonImmutable::now('UTC');

        if ($day->status !== ServiceDayStatus::Open || ! CutoffPolicy::acceptsOrders($now, $day->cutoff_at)) {
            throw self::refusal($serviceDate, $day->cutoff_at, $now);
        }

        // 日ごとの例外（D-63）。true＝臨時営業・false＝臨時休業・行が無ければ null
        $exception = KitchenClosure::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $qr->kitchen_id)
            ->where('date', $serviceDate)
            ->lock('for share')
            ->first()
            ?->is_open;

        if ($exception === false) {
            throw OrderRefused::because(OrderRefused::NOT_ACCEPTING, $serviceDate);
        }

        [$site, $seller, $kitchen] = $this->stillOpen($qr, $now) ?? throw OrderRefused::because(OrderRefused::GONE, $serviceDate);

        // 日の行を握っているので、この tx の間に注文は増えない（PENDING が切れて減ることはある・減っても断る向きにしか動かない）
        if ($exception === null && ! BusinessDay::isOpen($kitchen->business_weekdays, null, $serviceDate)
            && AcceptingDays::serviceDayIdsWithLiveOrders(self::orders()->where('kitchen_id', $qr->kitchen_id), [$day->id]) === []) {
            throw OrderRefused::because(OrderRefused::NOT_ACCEPTING, $serviceDate);
        }

        $items = $this->orderableItems($qr->kitchen_id, $serviceDate, $quantities);
        self::assertWithinDailyLimits($qr->kitchen_id, $day->id, $items, $quantities, $now, $serviceDate);

        $lines = self::lines($items, $site, $serviceDate, $quantities);
        // tx の前の見積りの後に、値段か加算額が変わっていても、範囲の外の注文を作らない
        $amount = self::assertChargeable($lines, $serviceDate);

        $order = new Order;
        $order->forceFill([
            'service_day_id' => $day->id,
            'site_id' => $site->id,
            'kitchen_id' => $qr->kitchen_id,
            'status' => OrderStatus::Pending,
            'hold_expires_at' => CheckoutWindow::holdExpiresAt($now),
            'livemode' => $this->stripe->livemode(),
            'access_token_hash' => $this->tokens->hash($accessToken),
            'amount' => $amount,
            'site_name_snapshot' => $site->name,
            'site_prefecture_snapshot' => $site->prefecture,
            'site_address_snapshot' => $site->address,
            'seller_id' => $seller->id,
            'stripe_account_id' => $this->stripe->accountId(),
            'notice_consent_version' => $consentVersion,
        ]);
        StateWrites::run(fn (): bool => $order->save());

        // 明細は 1 文で入れる（日の行を握る間を短くする）。一括の INSERT は cast を通らないので、区分は値・時刻は自分で詰める
        $stamp = $now->format('Y-m-d H:i:s.u');
        OrderLine::query()->insert(array_map(static fn (array $line): array => [
            'order_id' => $order->id,
            ...$line,
            'tax_category' => $line['tax_category']->value,
            'created_at' => $stamp,
        ], $lines));

        return [
            'order' => $order,
            'lineItems' => array_map(static fn (array $line): array => [
                'name' => $line['name'],
                'unit_amount' => $line['sale_price'],
                'quantity' => $line['quantity'],
            ], $lines),
        ];
    }

    /**
     * QR・現場・店・売り手の版が、まだ有効か（入口の GuestAccess と同じ条件）。有効なら現場と売り手の版と店。
     *
     * @return array{0: Site, 1: Seller, 2: Kitchen}|null
     */
    private function stillOpen(SiteQr $qr, DateTimeInterface $now): ?array
    {
        $current = SiteQr::query()->whereKey($qr->id)->whereNotNull('token_hash')->where('token_hash', $qr->token_hash)->exists();
        $site = Site::query()->whereKey($qr->site_id)->whereNull('stopped_at')->first();
        $kitchen = Kitchen::query()->whereKey($qr->kitchen_id)->first();
        $seller = Seller::current($now);

        if (! $current || $site === null || $kitchen === null || ! KitchenDirectory::isPublished($kitchen) || $seller === null) {
            return null;
        }

        return [$site, $seller, $kitchen];
    }

    /**
     * 上限のある品目（D-65）が、その日の残りより多く頼まれていないか。1 つでも多ければ、最初の品目（品目の並び順）の品名と残りで全部断る。
     * 上限のある品目が無ければ数えない。お弁当の日の行を握った後に呼ぶ（この tx の間に数は増えない）。
     *
     * @param  list<MenuItem>  $items  orderableItems の品目
     * @param  array<int, int>  $quantities
     *
     * @throws OrderRefused
     */
    private static function assertWithinDailyLimits(int $kitchenId, int $serviceDayId, array $items, array $quantities, DateTimeInterface $now, string $serviceDate): void
    {
        $limited = array_values(array_filter($items, static fn (MenuItem $item): bool => $item->daily_limit !== null));

        if ($limited === []) {
            return;
        }

        $counted = DailyLimitCounts::of($kitchenId, $serviceDayId, array_map(static fn (MenuItem $item): int => $item->id, $limited), $now);

        foreach ($limited as $item) {
            $remaining = DailyLimit::remaining($item->daily_limit, $counted[$item->id]);

            if ($remaining !== null && $quantities[$item->id] > $remaining) {
                throw OrderRefused::overDailyLimit($serviceDate, $item->name, $remaining);
            }
        }
    }

    /**
     * 明細の写し（品目の並び順 → id の順）。
     *
     * @param  list<MenuItem>  $items  orderableItems の品目
     * @param  array<int, int>  $quantities
     * @return list<array{menu_item_id: int, name: string, unit_price: int, sale_price: int, tax_category: TaxCategory, tax_rate: int, quantity: int}>
     */
    private static function lines(array $items, Site $site, string $serviceDate, array $quantities): array
    {
        return array_map(static fn (MenuItem $item): array => [
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'unit_price' => $item->unit_price,
            'sale_price' => SalePrice::of($item->unit_price, $site->markup),
            'tax_category' => $item->tax_category,
            'tax_rate' => TaxRates::rateFor($item->tax_category, $serviceDate),
            'quantity' => $quantities[$item->id],
        ], $items);
    }

    /**
     * 選んだ品目（品目の並び順 → id の順）。どれか 1 つでも、その店のその日に頼めない品目なら断る。
     * 日替わりの枠の印（is_daily）は見ず、ふつうの品目として品目の名前を写す（日替わりは一旦なくした・D-53）。
     *
     * @param  array<int, int>  $quantities
     * @return list<MenuItem>
     *
     * @throws OrderRefused
     */
    private function orderableItems(int $kitchenId, string $serviceDate, array $quantities): array
    {
        $items = MenuItem::query()
            ->withoutGlobalScope(KitchenScope::class)
            ->where('kitchen_id', $kitchenId)
            ->whereIn('id', array_keys($quantities))
            ->where('is_resting', false)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($items->count() !== count($quantities)) {
            throw OrderRefused::because(OrderRefused::MENU_CHANGED, $serviceDate);
        }

        return array_values($items->all());
    }

    /**
     * tx2: 決済画面を作れなかった注文を、PENDING を条件に EXPIRED にする（A-16 の監査は GUEST）。
     */
    private function expire(int $orderId, StripeRequestFailed $e): void
    {
        Log::warning('決済画面を作れなかったので、注文を時間切れにしました。', [
            'order_id' => $orderId,
            'exception' => class_basename($e),
            ...$e->context(),
        ]);

        DB::transaction(function () use ($orderId, $e): void {
            $affected = StateWrites::run(fn (): int => self::orders()
                ->whereKey($orderId)
                ->where('status', OrderStatus::Pending->value)
                ->update(['status' => OrderStatus::Expired->value]));

            if ($affected !== 1) {
                return;
            }

            $this->audit->write(ActorType::Guest, null, 'order.checkout_failed', 'order', $orderId, [
                'detail' => ['status' => OrderStatus::Expired->value, 'error' => class_basename($e)],
            ]);
        });
    }

    /**
     * 受付中でない日の断り。その日の受付終了を過ぎていれば ENDED（終わった時刻つき）、まだなら NOT_ACCEPTING。
     */
    private static function refusal(string $serviceDate, DateTimeInterface $cutoffAt, DateTimeInterface $now): OrderRefused
    {
        $endsAt = CutoffPolicy::orderingEndsAt($cutoffAt);

        return $now >= $endsAt
            ? OrderRefused::ended($serviceDate, $endsAt)
            : OrderRefused::because(OrderRefused::NOT_ACCEPTING, $serviceDate);
    }

    /**
     * 明細の合計の金額（売値 × 数）。受ける範囲（ChargeableAmount）の外なら断る。
     *
     * @param  list<array{sale_price: int, quantity: int, ...}>  $lines
     *
     * @throws OrderRefused
     */
    private static function assertChargeable(array $lines, string $serviceDate): int
    {
        $amount = array_sum(array_map(static fn (array $line): int => $line['sale_price'] * $line['quantity'], $lines));

        if (! ChargeableAmount::accepts($amount)) {
            throw OrderRefused::because(OrderRefused::AMOUNT_OUT_OF_RANGE, $serviceDate);
        }

        return $amount;
    }

    /**
     * @return Builder<Order>
     */
    private static function orders(): Builder
    {
        return Order::query()->withoutGlobalScope(KitchenScope::class);
    }
}
