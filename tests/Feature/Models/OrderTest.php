<?php

declare(strict_types=1);

use App\Domain\Order\OrderStatus;
use App\Domain\Order\RefundStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Kitchen\KitchenContext;
use App\Support\Kitchen\KitchenContextMissing;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 注文のモデル（設計書 §10-3・§11-2 の 1・§11-2 の 7）。
| 店の持ち物なので店の文脈で絞って引く。状態の列（status・refund_status・receipt_no・paid_at・refund_id）は StateWrites::run の中でしか書けない。
| 行は DB に直に足す（factory はまだ無い）。
*/

/**
 * 店の注文の行を DB に直に足す（お弁当の日と QR も作る）。id を返す。
 *
 * @param  array<string, mixed>  $values
 */
function orderModelRow(Kitchen $kitchen, Site $site, Seller $seller, array $values = []): int
{
    $dayId = DB::table('service_days')->where('kitchen_id', $kitchen->id)->value('id')
        ?? DB::table('service_days')->insertGetId([
            'kitchen_id' => $kitchen->id,
            'service_date' => '2026-12-10',
            'cutoff_at' => '2026-12-09 03:00:00.000000',
            'created_at' => '2026-12-06 00:00:00.000000',
            'updated_at' => '2026-12-06 00:00:00.000000',
        ]);

    if (! DB::table('site_qrs')->where(['site_id' => $site->id, 'kitchen_id' => $kitchen->id])->exists()) {
        SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    }

    return DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'livemode' => false,
        'amount' => 1300,
        'site_name_snapshot' => $site->name,
        'site_address_snapshot' => $site->address,
        'seller_id' => $seller->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', 'order-'.$kitchen->id),
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-08 01:00:00.000000',
        'updated_at' => '2026-12-08 01:00:00.000000',
        ...$values,
    ]);
}

// 表の 1 行を、cast を通さずに DB から読む
function orderModelRaw(int $id): array
{
    return (array) DB::table('orders')->where('id', $id)->first();
}

beforeEach(function (): void {
    $this->kitchenA = Kitchen::factory()->create();
    $this->kitchenB = Kitchen::factory()->create();
    $this->ownerA = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchenA->id]);
    $this->site = Site::factory()->create();
    $this->seller = Seller::factory()->create();

    $this->orderA = orderModelRow($this->kitchenA, $this->site, $this->seller);
    $this->orderB = orderModelRow($this->kitchenB, $this->site, $this->seller);
});

it('店の文脈が無いと引けない', function (): void {
    expect(fn () => Order::query()->get())->toThrow(KitchenContextMissing::class);
});

describe('店 A の文脈で', function (): void {
    beforeEach(function (): void {
        app(KitchenContext::class)->set($this->ownerA);
    });

    it('文脈の店の行だけが出て、列は型のとおりに読める', function (): void {
        $orders = Order::query()->get();

        expect($orders->pluck('id')->all())->toBe([$this->orderA]);

        $order = $orders->firstOrFail();
        expect($order->kitchen_id)->toBe($this->kitchenA->id)
            ->and($order->status)->toBe(OrderStatus::Pending)
            ->and($order->refund_status)->toBeNull()
            ->and($order->receipt_no)->toBeNull()
            ->and($order->livemode)->toBeFalse()
            ->and($order->amount)->toBe(1300)
            ->and($order->hold_expires_at->equalTo(CarbonImmutable::parse('2026-12-08 01:10:00', 'UTC')))->toBeTrue()
            ->and($order->paid_at)->toBeNull();
    });

    it('完了画面のトークンのハッシュは配列と JSON に出さない', function (): void {
        $order = Order::query()->findOrFail($this->orderA);

        expect($order->access_token_hash)->toBeString()
            ->and($order->toArray())->not->toHaveKey('access_token_hash')
            ->and($order->toJson())->not->toContain((string) $order->access_token_hash);
    });

    it('明細を注文から引ける', function (): void {
        $menuItemId = DB::table('menu_items')->insertGetId([
            'kitchen_id' => $this->kitchenA->id,
            'name' => '日替わり弁当',
            'unit_price' => 600,
            'created_at' => '2026-12-04 00:00:00.000000',
            'updated_at' => '2026-12-04 00:00:00.000000',
        ]);
        $line = new OrderLine;
        $line->forceFill([
            'order_id' => $this->orderA,
            'menu_item_id' => $menuItemId,
            'name' => '日替わり弁当',
            'unit_price' => 600,
            'sale_price' => 650,
            'tax_category' => 'REDUCED',
            'tax_rate' => 8,
            'quantity' => 2,
        ])->save();

        expect(Order::query()->findOrFail($this->orderA)->lines->pluck('id')->all())->toBe([$line->id]);
    });

    it('run の外で状態の列を入れて save すると断り、DB は変わらない', function (string $column, mixed $value): void {
        $order = Order::query()->findOrFail($this->orderA);
        $before = orderModelRaw($this->orderA);

        $order->forceFill([$column => $value]);

        expect(fn () => $order->save())->toThrow(LogicException::class, "状態の列（{$column}）は、決まった所でしか書き換えられません。");
        expect(orderModelRaw($this->orderA))->toBe($before);
    })->with([
        'status' => ['status', OrderStatus::Expired],
        'refund_status' => ['refund_status', RefundStatus::Pending],
        'receipt_no' => ['receipt_no', 1],
        'paid_at' => ['paid_at', CarbonImmutable::parse('2026-12-08 01:05:00', 'UTC')],
        'refund_id' => ['refund_id', 're_test_1'],
    ]);

    it('状態の列でない決済の ID は run の外でも書ける', function (): void {
        $order = Order::query()->findOrFail($this->orderA);

        $order->forceFill(['checkout_session_id' => 'cs_test_1', 'payment_intent_id' => 'pi_test_1'])->save();

        expect(orderModelRaw($this->orderA))->toMatchArray(['checkout_session_id' => 'cs_test_1', 'payment_intent_id' => 'pi_test_1']);
    });

    it('run の外で、一括の書き換えで状態の列を書くと断る', function (Closure $write, string $method): void {
        $before = orderModelRaw($this->orderA);

        expect(fn () => $write($this->orderA))
            ->toThrow(LogicException::class, "状態の列を持つ Order は、決まった所の外で {$method} できません。");
        expect(orderModelRaw($this->orderA))->toBe($before);
    })->with([
        'update の status' => [fn (int $id) => Order::query()->whereKey($id)->update(['status' => 'EXPIRED']), 'update'],
        'update の refund_status' => [fn (int $id) => Order::query()->whereKey($id)->update(['refund_status' => 'SUCCEEDED']), 'update'],
        'update の refund_id' => [fn (int $id) => Order::query()->whereKey($id)->update(['refund_id' => 're_test_1']), 'update'],
        'upsert' => [fn (int $id) => Order::query()->upsert([['id' => $id, 'amount' => 1]], ['id'], ['amount']), 'upsert'],
    ]);

    it('run の中では PAID にして受取番号と支払いの時刻を書ける', function (): void {
        $order = Order::query()->findOrFail($this->orderA);
        $paidAt = CarbonImmutable::parse('2026-12-08 01:05:00.123456', 'UTC');

        StateWrites::run(function () use ($order, $paidAt): void {
            $order->forceFill(['status' => OrderStatus::Paid, 'receipt_no' => 1, 'paid_at' => $paidAt])->save();
        });

        expect(orderModelRaw($this->orderA))->toMatchArray([
            'status' => 'PAID',
            'receipt_no' => 1,
            'paid_at' => '2026-12-08 01:05:00.123456',
        ]);
        expect(Order::query()->findOrFail($this->orderA)->status)->toBe(OrderStatus::Paid);
    });
});
