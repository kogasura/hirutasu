<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Order\CaptureStatus;
use App\Domain\Order\CheckoutWindow;
use App\Domain\Order\OrderStatus;
use App\Domain\Order\RefundStatus;
use App\Domain\Order\SalePrice;
use App\Domain\Order\TaxRates;
use App\Domain\Seller\AddressMode;
use App\Domain\ServiceDay\CutoffPolicy;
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
use App\Services\Order\ReceiptSequence;
use App\Support\Crypto\Tokens;
use App\Support\Kitchen\KitchenContext;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use DateInterval;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/*
| 手元の画面で、弁当屋の「今日」（/kitchen）と「明日」（/kitchen/tomorrow）に注文の数を出すための見本（手元だけ）。
| 実行: php artisan db:seed --class=SampleOrdersSeeder。APP_ENV が local でなければ何も書かずに止める。
| 見本専用の店を 1 つ作る（ほかの店には触らない）。ログインは sample-shop@example.test／password（手元だけの値）。
| 店は掲載中・7 曜日とも営業・締切は既定（前日 12:00）。品目 5 つ（上限で売り切れ・上限で残りあり・休み中を含む）・現場 3 か所。
| 注文は今日と明日（JST）の 2 日分。PAID のほかに、数えない PENDING・CANCELED・EXPIRED も混ぜる。Stripe は呼ばない。
| やり直せる: 店・品目・現場は名前で引いて、無ければ作る。その日の注文がもうあれば、その日は足さない。
| 次の日に流すと、今日は前の日に入れた「明日」の分のまま。足すのは新しい明日だけ。
| 品目・お弁当の日・注文は店の持ち物なので、見本の店の文脈を張って引く（BelongsToKitchen）。終わったら前の文脈に戻す。
| factory（Faker）は dev の依存なので使わない（seeder は本番の autoload にある）。
*/
final class SampleOrdersSeeder extends Seeder
{
    private const string EMAIL = 'sample-shop@example.test';

    private const string SHOP_NAME = '見本の弁当屋（手元）';

    /** Stripe のアカウントの控え（見本の値。Stripe は呼ばない） */
    private const string STRIPE_ACCOUNT = 'acct_sample_local';

    /**
     * 品目（キー => [品名, 店の価格, 1 日の上限, 休み中か]）。並び順はこの順。
     *
     * @var array<string, array{0: string, 1: int, 2: int|null, 3: bool}>
     */
    private const array MENU = [
        'karaage' => ['唐揚げ弁当', 650, null, false],
        'sake' => ['焼き鮭弁当', 700, null, false],
        'nori' => ['のり弁当', 500, 5, false],
        'shogayaki' => ['生姜焼き弁当', 680, 12, false],
        'katsudon' => ['カツ丼', 750, null, true],
    ];

    /**
     * 現場（キー => [名前, 都道府県, 住所, 加算額]）。
     *
     * @var array<string, array{0: string, 1: int, 2: string, 3: int}>
     */
    private const array SITES = [
        'a' => ['見本の現場 A（手元）', 20, '木曽郡木曽町福島 1-1', 0],
        'b' => ['見本の現場 B（手元）', 20, '木曽郡木曽町新開 2-2', 50],
        'c' => ['見本の現場 C（手元）', 20, '木曽郡上松町小川 3-3', 0],
    ];

    /**
     * 今日の注文（[状態, 現場, [品目 => 数]]）。PAID は 唐揚げ 10・焼き鮭 4・のり 4・生姜焼き 6 の 24 食。
     *
     * @var list<array{0: OrderStatus, 1: string, 2: array<string, int>}>
     */
    private const array TODAY = [
        [OrderStatus::Paid, 'a', ['karaage' => 3, 'sake' => 1]],
        [OrderStatus::Paid, 'b', ['shogayaki' => 2]],
        [OrderStatus::Paid, 'c', ['karaage' => 2, 'nori' => 2]],
        [OrderStatus::Paid, 'a', ['sake' => 2, 'shogayaki' => 1]],
        [OrderStatus::Paid, 'b', ['karaage' => 4]],
        [OrderStatus::Paid, 'c', ['nori' => 2, 'sake' => 1]],
        [OrderStatus::Paid, 'a', ['shogayaki' => 3, 'karaage' => 1]],
        [OrderStatus::Canceled, 'a', ['karaage' => 2]],
        [OrderStatus::Expired, 'b', ['sake' => 1]],
    ];

    /**
     * 明日の注文。PAID は 唐揚げ 6・焼き鮭 4・のり 5（上限 5 で売り切れ）・生姜焼き 7 の 22 食。
     * PENDING の生姜焼き 2 は決済画面の期限の中なので、残りに効く（上限 12 − 7 − 2 = 残り 3）。
     *
     * @var list<array{0: OrderStatus, 1: string, 2: array<string, int>}>
     */
    private const array TOMORROW = [
        [OrderStatus::Paid, 'a', ['karaage' => 2, 'nori' => 2]],
        [OrderStatus::Paid, 'b', ['shogayaki' => 3, 'sake' => 1]],
        [OrderStatus::Paid, 'c', ['nori' => 3, 'karaage' => 1]],
        [OrderStatus::Paid, 'a', ['sake' => 2, 'shogayaki' => 2]],
        [OrderStatus::Paid, 'b', ['karaage' => 3]],
        [OrderStatus::Paid, 'c', ['shogayaki' => 2, 'sake' => 1]],
        [OrderStatus::Pending, 'a', ['shogayaki' => 2]],
        [OrderStatus::Canceled, 'b', ['karaage' => 1]],
        [OrderStatus::Expired, 'c', ['nori' => 2]],
    ];

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('見本の注文は手元（APP_ENV=local）でだけ入れます。');
        }

        $now = CarbonImmutable::now('UTC');
        $previous = app(KitchenContext::class);
        app()->forgetInstance(KitchenContext::class);

        try {
            DB::transaction(function () use ($now): void {
                $account = $this->account($now);
                app(KitchenContext::class)->set($account);
                $kitchen = app(KitchenContext::class)->kitchen();

                $items = $this->menu($kitchen);
                $sites = $this->sites($kitchen, $now);
                $seller = Seller::current($now) ?? $this->seller($now);

                $today = JstDate::dateOf($now);
                $tomorrow = JstDate::dateOf(JstDate::startOfDay($today)->add(new DateInterval('P1D')));

                $this->orders($kitchen, $today, self::TODAY, $items, $sites, $seller, $now);
                $this->orders($kitchen, $tomorrow, self::TOMORROW, $items, $sites, $seller, $now);
            });
        } finally {
            app()->instance(KitchenContext::class, $previous);
        }
    }

    /**
     * 見本の店のオーナー。無ければ店（掲載中・7 曜日とも営業・はじめの情報は済み）と一緒に作る。
     */
    private function account(CarbonImmutable $now): KitchenAccount
    {
        $account = KitchenAccount::query()->where('email', self::EMAIL)->first();

        if ($account !== null) {
            return $account;
        }

        return StateWrites::run(function () use ($now): KitchenAccount {
            $kitchen = new Kitchen;
            $kitchen->forceFill([
                'name' => self::SHOP_NAME,
                'status' => KitchenStatus::Approved,
                'approved_via' => ApprovedVia::Auto,
                'published_at' => $now,
                'notify_email' => self::EMAIL,
                'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5, 6, 7])->toBits(),
            ]);
            $kitchen->save();

            $account = new KitchenAccount;
            $account->forceFill([
                'kitchen_id' => $kitchen->id,
                'email' => self::EMAIL,
                'password' => Hash::make('password'),
                // 暗号化は列の cast（PiiEncrypted）が行う
                'owner_name' => '見本 花子',
                'owner_phone' => '090-0000-0000',
                'consent_version' => config()->string('hirutasu.consent.kitchen_version'),
                'consent_at' => $now,
            ]);
            $account->save();

            return $account;
        });
    }

    /**
     * 品目（キー => 品目）。名前で引き（消した品目も）、無ければ作る。
     *
     * @return array<string, MenuItem>
     */
    private function menu(Kitchen $kitchen): array
    {
        $items = [];
        $sortOrder = 0;

        foreach (self::MENU as $key => [$name, $price, $limit, $resting]) {
            $sortOrder++;
            $item = MenuItem::query()->withTrashed()->where('name', $name)->first();

            if ($item === null) {
                $item = new MenuItem;
                $item->forceFill([
                    'kitchen_id' => $kitchen->id,
                    'name' => $name,
                    'unit_price' => $price,
                    'is_resting' => $resting,
                    'sort_order' => $sortOrder,
                    'daily_limit' => $limit,
                ]);
                $item->save();
            }

            $items[$key] = $item;
        }

        return $items;
    }

    /**
     * 現場（キー => 現場）と、見本の店の QR。名前で引き、無ければ作る。
     *
     * @return array<string, Site>
     */
    private function sites(Kitchen $kitchen, CarbonImmutable $now): array
    {
        $sites = [];

        foreach (self::SITES as $key => [$name, $prefecture, $address, $markup]) {
            $site = Site::query()->where('name', $name)->first();

            if ($site === null) {
                $site = new Site;
                $site->forceFill(['name' => $name, 'prefecture' => $prefecture, 'address' => $address, 'markup' => $markup]);
                $site->save();
            }

            if (! SiteQr::query()->where('site_id', $site->id)->where('kitchen_id', $kitchen->id)->exists()) {
                $qr = new SiteQr;
                $qr->forceFill([
                    'site_id' => $site->id,
                    'kitchen_id' => $kitchen->id,
                    'receipt_code' => ReceiptCodes::nextFor($site->id, $kitchen->id),
                    // トークンは捨てる（見本の QR は開けない）。形だけ本物と同じハッシュにする
                    'token_hash' => app(Tokens::class)->hash(Tokens::generateQr()),
                    'issued_at' => $now,
                ]);
                $qr->save();
            }

            $sites[$key] = $site;
        }

        return $sites;
    }

    /**
     * 売り手の版が 1 つも無いときに足す、見本の版（屋号とメールだけ）。
     */
    private function seller(CarbonImmutable $now): Seller
    {
        $seller = new Seller;
        $seller->forceFill([
            'trade_name' => 'ひるたす',
            'address_mode' => AddressMode::OnRequest,
            'email' => 'sample-seller@example.test',
            'valid_from' => $now,
        ]);
        $seller->save();

        return $seller;
    }

    /**
     * その日（JST の 'Y-m-d'）のお弁当の日（無ければ作る）と、注文と明細を足す。その日の注文がもうあれば何もしない。
     * PAID と CANCELED は受取番号を 1 から振る。PENDING は今から決済画面の期限の中に置く。
     *
     * @param  list<array{0: OrderStatus, 1: string, 2: array<string, int>}>  $orders
     * @param  array<string, MenuItem>  $items
     * @param  array<string, Site>  $sites
     */
    private function orders(Kitchen $kitchen, string $date, array $orders, array $items, array $sites, Seller $seller, CarbonImmutable $now): void
    {
        $day = ServiceDay::query()->where('service_date', $date)->first() ?? $this->serviceDay($kitchen, $date);

        if (Order::query()->where('service_day_id', $day->id)->exists()) {
            return;
        }

        // 締切の後の日は、締切の 1 時間前に頼まれた形にする
        $placedAt = $now < $day->cutoff_at ? $now : $day->cutoff_at->subHour();
        $receiptNo = 0;

        foreach ($orders as [$status, $siteKey, $quantities]) {
            $site = $sites[$siteKey];
            $lines = [];

            foreach ($quantities as $itemKey => $quantity) {
                $item = $items[$itemKey];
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

            $pending = $status === OrderStatus::Pending;
            $receipted = $status === OrderStatus::Paid || $status === OrderStatus::Canceled;
            $createdAt = $pending ? $now : $placedAt;

            $order = new Order;
            $order->forceFill([
                'service_day_id' => $day->id,
                'site_id' => $site->id,
                'kitchen_id' => $kitchen->id,
                'status' => $status,
                'hold_expires_at' => CheckoutWindow::holdExpiresAt($createdAt),
                'livemode' => false,
                'receipt_no' => $receipted ? ++$receiptNo : null,
                ...($receipted ? ReceiptSequence::next($site->id, $kitchen->id) : []),
                'amount' => array_sum(array_map(static fn (array $line): int => $line['sale_price'] * $line['quantity'], $lines)),
                // PAID から取り消して返金を終えた形（片付けが返金を頼み直さない）
                'refund_status' => $status === OrderStatus::Canceled ? RefundStatus::Succeeded : null,
                'site_name_snapshot' => $site->name,
                'site_prefecture_snapshot' => $site->prefecture,
                'site_address_snapshot' => $site->address,
                'seller_id' => $seller->id,
                'stripe_account_id' => self::STRIPE_ACCOUNT,
                'paid_at' => $receipted ? $placedAt : null,
                // 即時決済と同じく、受けた時刻に確定済み（hirutasu:capture は拾わない・D-116）
                'capture_status' => $receipted ? CaptureStatus::Captured : null,
                'captured_at' => $receipted ? $placedAt : null,
                'notice_consent_version' => config()->string('hirutasu.consent.guest_notice_version'),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            StateWrites::run(fn (): bool => $order->save());

            foreach ($lines as $line) {
                $orderLine = new OrderLine;
                $orderLine->forceFill(['order_id' => $order->id, ...$line, 'created_at' => $createdAt]);
                $orderLine->save();
            }
        }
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
