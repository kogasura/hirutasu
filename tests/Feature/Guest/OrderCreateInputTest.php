<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Scopes\KitchenScope;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeGateway;

uses(RefreshDatabase::class);

/*
| 注文者の注文の作成（POST /g/{token}・M3 の計画 PR-8）のうち、入力の誤りと境目で通す例を HTTP で確かめる。
| 作る・断るは OrderCreateTest.php で見る。時刻は同じく 2026-12-02（水）10:28（JST）に止める。受付中の日は 12/3・12/4・12/7・12/8・12/9。
*/

/** 見本の場面の今（JST の 2026-12-02 10:28） */
const ORDER_INPUT_NOW = '2026-12-02 01:28:00';

/**
 * 掲載中の店・現場・QR・今効く売り手の版を置き、QR のトークンと店を返す。
 *
 * @return array{token: string, kitchen: Kitchen}
 */
function orderInputSeed(): array
{
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => now(),
    ]);
    $site = Site::factory()->create();
    $token = Tokens::generate();
    SiteQr::factory()->create([
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'token_hash' => app(Tokens::class)->hash($token),
    ]);
    Seller::factory()->create(['valid_from' => now()->subDay()]);

    return ['token' => $token, 'kitchen' => $kitchen];
}

/**
 * 店の品目を 1 つ作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function orderInputItem(Kitchen $kitchen, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, ...$attributes]);
}

/**
 * 今の承諾の文の版（画面が送る値）。
 */
function orderInputConsent(): string
{
    return config()->string('hirutasu.consent.guest_notice_version');
}

/**
 * 送る中身（日付・品目の数・承諾の版）。
 *
 * @param  array<int|string, mixed>  $qty
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function orderInputData(array $qty, string $date = '2026-12-03', array $extra = []): array
{
    return ['service_date' => $date, 'qty' => $qty, 'consent_version' => orderInputConsent(), ...$extra];
}

/**
 * メニュー（12/3 を選んだ画面）から「決済へ」を押す。
 *
 * @param  array<string, mixed>  $data
 */
function orderInputPost(string $token, array $data): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->from('/g/'.$token.'?date=2026-12-03')
        ->post('/g/'.$token, $data);
}

function orderInputOnly(): Order
{
    return Order::query()->withoutGlobalScope(KitchenScope::class)->sole();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(ORDER_INPUT_NOW, 'UTC'));
    $this->stripe = FakeStripeGateway::install();
});

describe('入力の誤り', function (): void {
    it('形の違う入力は断ってメニューへ戻し、何も作らない', function (Closure $data, string $field, string $message): void {
        $seed = orderInputSeed();
        $ids = [orderInputItem($seed['kitchen'])->id, orderInputItem($seed['kitchen'])->id];

        orderInputPost($seed['token'], $data($seed['kitchen'], $ids))
            ->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')
            ->assertSessionHasErrors([str_replace('{first}', (string) $ids[0], $field) => $message]);

        expect(DB::table('service_days')->count())->toBe(0)
            ->and(DB::table('orders')->count())->toBe(0);
        $this->stripe->assertNothingCalled();
    })->with([
        '21 種類' => [function (Kitchen $kitchen, array $ids): array {
            for ($i = count($ids); $i < 21; $i++) {
                $ids[] = orderInputItem($kitchen)->id;
            }

            return orderInputData(array_fill_keys($ids, '1'));
        }, 'qty', '1 回に 20 種類までです'],
        '数でない字' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => 'abc']), 'qty.{first}', '1〜99 で入れてください'],
        '承諾の版が古い' => [fn (Kitchen $kitchen, array $ids): array => orderInputData([$ids[0] => '1'], extra: ['consent_version' => '2026-11-old']), 'consent_version', '内容を確かめて、もう一度「決済へ」を押してください'],
    ]);

    it('開けない QR は、入力が誤っていても入力を見ずに一律 404 で、何も作らない（D-42）', function (Closure $data): void {
        $seed = orderInputSeed();
        $item = orderInputItem($seed['kitchen']);
        $body = $data($item->id);

        orderInputPost(Tokens::generate(), $body)->assertNotFound()->assertSessionHasNoErrors();

        // 開ける QR なら同じ入力は誤りでメニューへ戻す（差は QR を開けるかどうかだけ）
        orderInputPost($seed['token'], $body)->assertRedirect('/g/'.$seed['token'].'?date=2026-12-03')->assertSessionHasErrors();

        expect(DB::table('service_days')->count())->toBe(0)
            ->and(DB::table('orders')->count())->toBe(0);
        $this->stripe->assertNothingCalled();
    })->with([
        '数が 120' => [fn (int $id): array => orderInputData([$id => '120'])],
    ]);

    it('1〜99 と 20 種類ちょうどは通る', function (): void {
        $seed = orderInputSeed();
        $qty = [];

        for ($i = 0; $i < 20; $i++) {
            $qty[orderInputItem($seed['kitchen'], ['unit_price' => 100])->id] = $i === 0 ? '99' : '1';
        }

        orderInputPost($seed['token'], orderInputData($qty))->assertStatus(303);

        expect(OrderLine::query()->count())->toBe(20)
            ->and(orderInputOnly()->amount)->toBe(100 * 99 + 100 * 19);
    });
});
