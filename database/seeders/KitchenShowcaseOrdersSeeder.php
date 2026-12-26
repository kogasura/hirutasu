<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Menu\TaxCategory;
use App\Domain\Order\CaptureStatus;
use App\Domain\Order\CheckoutWindow;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\SalePrice;
use App\Domain\Order\TaxRates;
use App\Domain\ServiceDay\CutoffPolicy;
use App\Domain\ServiceDay\ServiceCalendar;
use App\Domain\Time\JstDate;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Seller;
use App\Models\ServiceDay;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Ops\ReceiptCodes;
use App\Services\Order\AcceptingDays;
use App\Services\Order\CutoffDispatcher;
use App\Services\Order\ReceiptSequence;
use App\Support\Kitchen\KitchenContext;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/*
| 本番の見せるための店（三村商店・kitchens.id=2）の「今日」（/kitchen）と「明日」（/kitchen/tomorrow）に数を出す見本の注文（設計書 §9-10・D-70）。
| 実行: php artisan db:seed --class=KitchenShowcaseOrdersSeeder --force。本番で流すので APP_ENV では止めない。
|
| 入れた見本は消さない（試験の注文は消さず livemode=false で外す）。見本の印は stripe_account_id = 'acct_hirutasu_sample'。
| 流した日を基準に、注文がまだ 1 件も無い日にだけ足す。同じ日に流し直しても増えず、次の日に流すと新しい日の分だけ増える。
| 足す日が無ければ、何も書かずに終える。
|
| 止める（何も書かない）とき: 店の id と名前が合わない・消した店（SoftDeletes の scope で外れる）・アカウントが無い・売り手の版が無い・
| 注文に使える品目が 0・名前で見つけた見本の現場が止まっていない・品目の上限が小さく足せる注文が 0 件。店・アカウント・品目・売り手の版は作らない。
|
| 書く物:
| - 止めた見本の現場 3 つと、その現場 × 店の QR（トークンは無い・お客さんは開けない）。
| - 今日（お弁当の日なら）・次のお弁当の日・その次のお弁当の日（/kitchen/tomorrow と同じ ServiceCalendar の決め方）のお弁当の日（無ければ作る）。
| - PAID の注文だけ。Stripe の ID・完了画面のトークンは持たない（片付け・Stripe・メールは PAID だけの行に触らない）。
|   その日に注文がもう 1 件でもあれば（本物でも）、その日は足さない（本物と混ぜない）。
|
| 品目・お弁当の日・注文は店の持ち物なので、店の文脈を張って引く（BelongsToKitchen）。終わったら前の文脈に戻す。
| factory（Faker）は dev の依存なので使わない（seeder は本番の autoload にある）。
*/
final class KitchenShowcaseOrdersSeeder extends Seeder
{
    private const int KITCHEN_ID = 2;

    private const string KITCHEN_NAME = '三村商店';

    /** Stripe のアカウントの控え（見本の印。Stripe は呼ばない。発注の知らせはこの印の注文を数えない） */
    private const string STRIPE_ACCOUNT = CutoffDispatcher::SAMPLE_STRIPE_ACCOUNT;

    /**
     * 見本の現場（[名前, 都道府県, 住所, 加算額]）。止めた状態で作る。注文は上から順に回して割り当てる。
     *
     * @var list<array{0: string, 1: int, 2: string, 3: int}>
     */
    private const array SITES = [
        ['見本の現場 A（試験）', 20, '木曽郡木曽町福島（見本）', 0],
        ['見本の現場 B（試験）', 20, '木曽郡木曽町新開（見本）', 0],
        ['見本の現場 C（試験）', 20, '木曽郡木曽町日義（見本）', 0],
    ];

    /**
     * 1 日分の注文（品目の位置 => 数）。位置は店の品目の並び順（sort_order）で 0 から。品目が少なければ数で割った余りの位置に寄せる。
     * 品目が 5 つなら 7・5・4・3・2 の 21 食。
     *
     * @var list<array<int, int>>
     */
    private const array ORDERS = [
        [0 => 2, 1 => 1],
        [2 => 2],
        [1 => 2, 3 => 1],
        [0 => 3],
        [4 => 1, 2 => 1],
        [1 => 2, 0 => 1],
        [3 => 2, 2 => 1],
        [0 => 1, 4 => 1],
    ];

    /** 今日より後に入れるお弁当の日の数（次とその次） */
    private const int NEXT_DAYS = 2;

    /** 注文と注文の間の分（頼まれた時刻を並べる） */
    private const int MINUTES_BETWEEN_ORDERS = 5;

    public function run(): void
    {
        $now = CarbonImmutable::now('UTC');
        $account = $this->account();
        $seller = Seller::current($now) ?? throw new RuntimeException('売り手の版がありません。見本の注文は入れません。');

        $previous = app(KitchenContext::class);
        app()->forgetInstance(KitchenContext::class);

        try {
            app(KitchenContext::class)->set($account);
            $kitchen = app(KitchenContext::class)->kitchen();

            $added = $this->seed($kitchen, $seller, $now);
        } finally {
            app()->instance(KitchenContext::class, $previous);
        }

        if (! isset($this->command)) {
            return;
        }

        if ($added === null) {
            $this->command->info('どの日にも注文がもうあります。何も書きません。');

            return;
        }

        foreach ($added['days'] as $date => [$orders, $meals]) {
            $this->command->info($orders === 0
                ? "{$date}: 足していません（注文がもうあるか、品目の上限が小さい）。"
                : "{$date}: {$orders} 件・{$meals} 食を足しました。");
        }

        $this->command->info('見本の現場の id: '.implode('・', $added['sites']));
    }

    /**
     * 現場・QR・お弁当の日・注文を 1 つのトランザクションで書く。足す日が無ければ null。足せる注文が 0 件なら止めて、全部を戻す。
     *
     * @return array{sites: list<int>, days: array<string, array{0: int, 1: int}>}|null
     */
    private function seed(Kitchen $kitchen, Seller $seller, CarbonImmutable $now): ?array
    {
        $items = $this->items();
        $dates = $this->dates($kitchen, $now);

        // 早く抜けるための下見。足すかどうかは、お弁当の日の行を握った後に orders() が決める
        if (! array_any($dates, static fn (string $date): bool => ! Order::query()
            ->whereIn('service_day_id', ServiceDay::query()->where('service_date', $date)->select('id'))
            ->exists())) {
            return null;
        }

        return DB::transaction(function () use ($kitchen, $items, $dates, $seller, $now): array {
            $sites = array_map(fn (array $site): Site => $this->site($site, $kitchen, $now), self::SITES);
            $added = [];

            foreach ($dates as $date) {
                $added[$date] = $this->orders($kitchen, $date, $items, $sites, $seller, $now);
            }

            if (array_sum(array_column($added, 0)) === 0) {
                throw new RuntimeException('足せる注文がありません（品目の上限が小さいか、流している間に注文が入った）。何も書きません。');
            }

            return ['sites' => array_map(static fn (Site $site): int => $site->id, $sites), 'days' => $added];
        });
    }

    /**
     * 店 2（名前が合う・消していない）のオーナー。合わなければ止める。消した店とアカウントは SoftDeletes の scope で外れる。
     */
    private function account(): KitchenAccount
    {
        $kitchen = Kitchen::query()->find(self::KITCHEN_ID);

        if ($kitchen === null || $kitchen->name !== self::KITCHEN_NAME) {
            throw new RuntimeException('店 '.self::KITCHEN_ID.'（'.self::KITCHEN_NAME.'）が見つかりません。見本の注文は入れません。');
        }

        return KitchenAccount::query()->where('kitchen_id', $kitchen->id)->orderBy('id')->first()
            ?? throw new RuntimeException('店 '.self::KITCHEN_ID.' のアカウントがありません。見本の注文は入れません。');
    }

    /**
     * 注文に使える品目（消していない・休み中でない）を並び順で。0 なら止める。消した品目は SoftDeletes の scope で外れる。
     *
     * @return list<MenuItem>
     */
    private function items(): array
    {
        $items = array_values(MenuItem::query()->where('is_resting', false)->orderBy('sort_order')->orderBy('id')->get()->all());

        if ($items === []) {
            throw new RuntimeException('注文に使える品目がありません。見本の注文は入れません。');
        }

        return $items;
    }

    /**
     * 見本を入れる日（JST の 'Y-m-d'）。今日がお弁当の日なら今日と、次とその次のお弁当の日（弁当屋の画面と同じ決め方・DayCounts）。
     * 翌日に画面を開いても、今日と明日の両方に数が出るように、お弁当の日を 2 つ先まで入れる（ユーザーの決定 2026-12-08）。
     *
     * @return list<string>
     */
    private function dates(Kitchen $kitchen, CarbonImmutable $now): array
    {
        $today = JstDate::dateOf($now);
        $days = AcceptingDays::of($kitchen, $now);
        $created = array_values($days['created']);
        $dates = [];

        if (ServiceCalendar::isServiceDate($today, $kitchen->business_weekdays, $days['exceptions'][$today] ?? null, $days['created'][$today] ?? null)) {
            $dates[] = $today;
        }

        $from = $today;

        for ($i = 0; $i < self::NEXT_DAYS; $i++) {
            $from = ServiceCalendar::nextServiceDate($from, $kitchen->business_weekdays, $days['exceptions'], $created);

            if ($from === null) {
                break;
            }

            $dates[] = $from;
        }

        return $dates;
    }

    /**
     * 見本の現場（止めた状態）と、その現場 × 店の QR（トークンを持たない）。名前で引き、無ければ作る。見つけた現場が止まっていなければ止める。
     *
     * @param  array{0: string, 1: int, 2: string, 3: int}  $definition
     */
    private function site(array $definition, Kitchen $kitchen, CarbonImmutable $now): Site
    {
        [$name, $prefecture, $address, $markup] = $definition;
        $site = Site::query()->where('name', $name)->first();

        if ($site === null) {
            $site = new Site;
            $site->forceFill(['name' => $name, 'prefecture' => $prefecture, 'address' => $address, 'markup' => $markup, 'stopped_at' => $now]);
            $site->save();
        } elseif ($site->stopped_at === null) {
            // 同じ名前の動いている現場に、見本の注文を足さない
            throw new RuntimeException("現場「{$name}」が止まっていません。見本の注文は入れません。");
        }

        if (! SiteQr::query()->where('site_id', $site->id)->where('kitchen_id', $kitchen->id)->exists()) {
            $qr = new SiteQr;
            // token_hash が NULL は止めた QR（お客さんが開けない）。注文の複合 FK の相手にだけ使う
            $qr->forceFill([
                'site_id' => $site->id,
                'kitchen_id' => $kitchen->id,
                'receipt_code' => ReceiptCodes::nextFor($site->id, $kitchen->id),
                'token_hash' => null,
                'issued_at' => null,
            ]);
            $qr->save();
        }

        return $site;
    }

    /**
     * その日（JST の 'Y-m-d'）のお弁当の日（無ければ作る）に PAID の注文を足し、[件数, 食数] を返す。その日に注文がもうあれば何もしない。
     * 上限のある品目は上限の半分まで（見せるときに、お客さんの画面から頼める残りを置く）。その日の連番は 1 から、受取番号は現場ごとの通しの続き。頼んだ時刻は締切の 1 時間前か今の早い方から前に並べる。
     *
     * @param  list<MenuItem>  $items
     * @param  list<Site>  $sites
     * @return array{0: int, 1: int}
     */
    private function orders(Kitchen $kitchen, string $date, array $items, array $sites, Seller $seller, CarbonImmutable $now): array
    {
        // 行を握ってから注文の有無を見る（公開の注文の作成と一列に並べる・§12-1）
        $day = ServiceDay::query()->where('service_date', $date)->lockForUpdate()->first();

        if ($day !== null && Order::query()->where('service_day_id', $day->id)->exists()) {
            return [0, 0];
        }

        $day ??= $this->serviceDay($kitchen, $date);
        $base = $now->min($day->cutoff_at->subHour());
        $left = [];
        foreach ($items as $item) {
            $left[$item->id] = $item->daily_limit === null ? null : intdiv($item->daily_limit, 2);
        }

        $receiptNo = 0;
        $meals = 0;

        foreach (self::ORDERS as $index => $pattern) {
            $site = $sites[$index % count($sites)];
            $lines = $this->lines($pattern, $items, $left, $site, $date);

            if ($lines === []) {
                continue;
            }

            $placedAt = $base->subMinutes(self::MINUTES_BETWEEN_ORDERS * (count(self::ORDERS) - $index));
            $order = new Order;
            $order->forceFill([
                'service_day_id' => $day->id,
                'site_id' => $site->id,
                'kitchen_id' => $kitchen->id,
                'status' => OrderStatus::Paid,
                'hold_expires_at' => CheckoutWindow::holdExpiresAt($placedAt),
                'livemode' => false,
                'receipt_no' => ++$receiptNo,
                ...ReceiptSequence::next($site->id, $kitchen->id),
                'amount' => array_sum(array_map(static fn (array $line): int => $line['sale_price'] * $line['quantity'], $lines)),
                'site_name_snapshot' => $site->name,
                'site_prefecture_snapshot' => $site->prefecture,
                'site_address_snapshot' => $site->address,
                'seller_id' => $seller->id,
                'stripe_account_id' => self::STRIPE_ACCOUNT,
                'paid_at' => $placedAt,
                // 即時決済と同じく、受けた時刻に確定済み（hirutasu:capture は拾わない・D-116）
                'capture_status' => CaptureStatus::Captured,
                'captured_at' => $placedAt,
                'notice_consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
                'created_at' => $placedAt,
                'updated_at' => $placedAt,
            ]);
            StateWrites::run(fn (): bool => $order->save());

            foreach ($lines as $line) {
                $orderLine = new OrderLine;
                $orderLine->forceFill(['order_id' => $order->id, ...$line, 'created_at' => $placedAt]);
                $orderLine->save();
                $meals += $line['quantity'];
            }
        }

        return [$receiptNo, $meals];
    }

    /**
     * 1 件の注文の明細。品目の位置を品目に当て（同じ品目は足す）、上限のある品目は残り（$left）で切り詰めて減らす。
     *
     * @param  array<int, int>  $pattern
     * @param  list<MenuItem>  $items
     * @param  array<int, int|null>  $left  品目の id => 残り（上限なしは null）
     * @return list<array{menu_item_id: int, name: string, unit_price: int, sale_price: int, tax_category: TaxCategory, tax_rate: int, quantity: int}>
     */
    private function lines(array $pattern, array $items, array &$left, Site $site, string $date): array
    {
        $quantities = [];
        foreach ($pattern as $position => $quantity) {
            $item = $items[$position % count($items)];
            $quantities[$item->id] = ($quantities[$item->id] ?? 0) + $quantity;
        }

        $lines = [];
        foreach ($items as $item) {
            $quantity = $quantities[$item->id] ?? 0;

            if ($left[$item->id] !== null) {
                $quantity = min($quantity, $left[$item->id]);
                $left[$item->id] -= $quantity;
            }

            if ($quantity === 0) {
                continue;
            }

            $lines[] = [
                'menu_item_id' => $item->id,
                'name' => $item->name,
                'unit_price' => $item->unit_price,
                'sale_price' => SalePrice::of($item->unit_price, $site->markup),
                'tax_category' => $item->tax_category,
                'tax_rate' => TaxRates::rateFor($item->tax_category, $date),
                'quantity' => $quantity,
            ];
        }

        return $lines;
    }

    /**
     * その日のお弁当の日を作る。締切は店の決まりで焼き込む（OrderPlacement と同じ）。
     */
    private function serviceDay(Kitchen $kitchen, string $date): ServiceDay
    {
        $day = new ServiceDay;
        $day->forceFill([
            'kitchen_id' => $kitchen->id,
            'service_date' => $date,
            'cutoff_at' => CutoffPolicy::cutoffAt($date, $kitchen->cutoffRule()),
        ]);
        $day->save();

        return $day;
    }
}
