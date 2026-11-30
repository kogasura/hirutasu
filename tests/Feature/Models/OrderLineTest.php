<?php

declare(strict_types=1);

use App\Domain\Menu\TaxCategory;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\OrderLine;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| 注文の明細のモデル（設計書 §10-3・D-28）。足すだけで、書き換えも消しもしない（モデルでもクエリビルダーでも止める）。
| 親の注文の行は DB に直に足す（factory はまだ無い）。
*/

beforeEach(function (): void {
    $kitchen = Kitchen::factory()->create();
    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    $this->menuItem = MenuItem::factory()->create(['kitchen_id' => $kitchen->id]);

    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => '2026-12-10',
        'cutoff_at' => '2026-12-09 03:00:00.000000',
        'created_at' => '2026-12-06 00:00:00.000000',
        'updated_at' => '2026-12-06 00:00:00.000000',
    ]);

    $this->orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'hold_expires_at' => '2026-12-08 01:10:00.000000',
        'livemode' => false,
        'amount' => 1300,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => Seller::factory()->create()->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-08 01:00:00.000000',
        'updated_at' => '2026-12-08 01:00:00.000000',
    ]);
});

/**
 * 明細を 1 行足す（モデルで）。
 */
function orderLineAdd(int $orderId, int $menuItemId): OrderLine
{
    $line = new OrderLine;
    $line->forceFill([
        'order_id' => $orderId,
        'menu_item_id' => $menuItemId,
        'name' => '日替わり弁当',
        'unit_price' => 600,
        'sale_price' => 650,
        'tax_category' => TaxCategory::Reduced,
        'tax_rate' => 8,
        'quantity' => 2,
    ])->save();

    return $line;
}

it('明細を足せて、created_at は入り、updated_at の列は書かず、列は型のとおりに読める', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 01:00:00.123456', 'UTC'));

    $line = orderLineAdd($this->orderId, $this->menuItem->id);

    $row = (array) DB::table('order_lines')->where('id', $line->id)->first();
    expect($row)->toMatchArray([
        'order_id' => $this->orderId,
        'tax_category' => 'REDUCED',
        'created_at' => '2026-12-08 01:00:00.123456',
    ])->and($row)->not->toHaveKey('updated_at');

    $read = OrderLine::query()->findOrFail($line->id);
    expect($read->tax_category)->toBe(TaxCategory::Reduced)
        ->and($read->unit_price)->toBe(600)
        ->and($read->sale_price)->toBe(650)
        ->and($read->tax_rate)->toBe(8)
        ->and($read->quantity)->toBe(2);
});

it('モデルの書き換えは LogicException で、行は変わらない', function (string $method): void {
    $line = orderLineAdd($this->orderId, $this->menuItem->id);

    $line->forceFill(['quantity' => 3]);

    expect(fn () => $line->{$method}())->toThrow(LogicException::class, '注文の明細は書き換えられません。');
    expect(DB::table('order_lines')->where('id', $line->id)->value('quantity'))->toBe(2);
})->with(['save', 'saveQuietly']);

it('モデルの消しは LogicException で、行は残る', function (string $method): void {
    $line = orderLineAdd($this->orderId, $this->menuItem->id);

    expect(fn () => $line->{$method}())->toThrow(LogicException::class, '注文の明細は消せません。');
    expect(DB::table('order_lines')->where('id', $line->id)->exists())->toBeTrue();
})->with(['delete', 'deleteQuietly', 'forceDelete']);

it('クエリビルダーの一括の書き換えと消しは LogicException で、行は変わらない', function (Closure $call): void {
    $line = orderLineAdd($this->orderId, $this->menuItem->id);
    // モデルの increment は投げる前にモデルの値を変えるので、id を先に控える
    $id = $line->id;
    $before = (array) DB::table('order_lines')->where('id', $id)->first();

    expect(fn () => $call($line))->toThrow(LogicException::class);

    expect((array) DB::table('order_lines')->where('id', $id)->first())->toBe($before)
        ->and(DB::table('order_lines')->count())->toBe(1);
})->with([
    'update' => [fn (OrderLine $line) => OrderLine::query()->where('id', $line->id)->update(['quantity' => 3])],
    'upsert' => [fn (OrderLine $line) => OrderLine::query()->upsert([['id' => $line->id, 'quantity' => 3]], ['id'], ['quantity'])],
    'delete' => [fn (OrderLine $line) => OrderLine::query()->where('id', $line->id)->delete()],
    'forceDelete' => [fn (OrderLine $line) => OrderLine::query()->where('id', $line->id)->forceDelete()],
    'increment' => [fn (OrderLine $line) => OrderLine::query()->where('id', $line->id)->increment('quantity')],
    'decrement' => [fn (OrderLine $line) => OrderLine::query()->where('id', $line->id)->decrement('quantity')],
    'incrementEach' => [fn (OrderLine $line) => OrderLine::query()->where('id', $line->id)->incrementEach(['quantity' => 1])],
    'decrementEach' => [fn (OrderLine $line) => OrderLine::query()->where('id', $line->id)->decrementEach(['quantity' => 1])],
    'touch' => [fn (OrderLine $line) => OrderLine::query()->where('id', $line->id)->touch('created_at')],
    'updateOrInsert' => [fn (OrderLine $line) => OrderLine::query()->updateOrInsert(['id' => $line->id], ['quantity' => 3])],
    'updateFrom' => [fn (OrderLine $line) => OrderLine::query()->where('order_lines.id', $line->id)->updateFrom(['quantity' => 3])],
    'truncate' => [fn (OrderLine $line) => OrderLine::query()->truncate()],
    'モデルの increment' => [fn (OrderLine $line) => $line->increment('quantity')],
]);
