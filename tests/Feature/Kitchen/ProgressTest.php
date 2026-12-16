<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
| 進み具合（設計書 K-11）: 承知しました → 作り終えました → 届けました（現場ごと）。
| 今は JST の 2026-12-03（木）10:00。今日（12/3）は締切（前日 12:00）の後、明日（12/4）は締切の前。
*/

/**
 * その店のその日にお弁当の日（無ければ作る・締切は前日 12:00 JST）と、status の注文を 1 件足す。明細は [品目, 数] の一覧。
 *
 * @param  list<array{0: MenuItem, 1: int}>  $lines
 * @param  Site|null  $site  現場（null なら新しく作る）
 */
function progressAddOrder(Kitchen $kitchen, string $date, string $status, array $lines, ?Site $site = null): void
{
    $dayId = DB::table('service_days')->where('kitchen_id', $kitchen->id)->where('service_date', $date)->value('id');

    if (! is_int($dayId)) {
        $dayId = DB::table('service_days')->insertGetId([
            'kitchen_id' => $kitchen->id,
            'service_date' => $date,
            'cutoff_at' => CarbonImmutable::parse($date.' 12:00:00', 'Asia/Tokyo')->subDay()->utc()->format('Y-m-d H:i:s.u'),
            'created_at' => '2026-12-01 00:00:00.000000',
            'updated_at' => '2026-12-01 00:00:00.000000',
        ]);
    }

    $site ??= Site::factory()->create();

    if (! SiteQr::query()->where('site_id', $site->id)->where('kitchen_id', $kitchen->id)->exists()) {
        SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    }

    // PAID と、PAID から取り消した CANCELED は受取番号を持つ（CHECK）
    $receiptNo = in_array($status, ['PAID', 'CANCELED'], true)
        ? ((int) DB::table('orders')->where('service_day_id', $dayId)->max('receipt_no')) + 1
        : null;

    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => $status,
        'receipt_no' => $receiptNo,
        'paid_at' => $status === 'PAID' ? '2026-12-02 01:00:00.000000' : null,
        'hold_expires_at' => '2026-12-02 01:10:00.000000',
        'livemode' => false,
        'amount' => 1300,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => Seller::factory()->create()->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-11-01',
        'created_at' => '2026-12-02 01:00:00.000000',
        'updated_at' => '2026-12-02 01:00:00.000000',
    ]);

    foreach ($lines as [$item, $quantity]) {
        DB::table('order_lines')->insert([
            'order_id' => $orderId,
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'unit_price' => 650,
            'sale_price' => 650,
            'tax_category' => 'REDUCED',
            'tax_rate' => 8,
            'quantity' => $quantity,
            'created_at' => '2026-12-02 01:00:00.000000',
        ]);
    }
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 01:00:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create([
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
    ]);
    $this->item = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->sites = Site::factory()->count(2)->create();
    $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]), 'kitchen');
});

it('今日の注文を、承知 → 作り終えた → 現場ごとに届けた、と順に進める', function (): void {
    foreach ($this->sites as $site) {
        progressAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->item, 2]], $site);
    }

    [$first, $second] = [$this->sites[0]->id, $this->sites[1]->id];
    $this->get('/kitchen')->assertSee('data-accept', false)->assertDontSee('data-cook', false)->assertDontSee('data-deliver', false);

    $this->post('/kitchen/day/2026-12-03/accept')->assertRedirect('/kitchen');
    // お金の扱いを変えない（CLOSED にすると、後から届いた支払いが自動で返金になる）
    expect(DB::table('service_days')->value('status'))->toBe('OPEN');
    $this->get('/kitchen')->assertSee('4食の注文を承知しました')->assertSee('data-cook', false)->assertDontSee('data-deliver', false);

    $this->post('/kitchen/day/2026-12-03/cook')->assertRedirect('/kitchen');
    $this->get('/kitchen')->assertSee('配達完了 0/2')->assertSee('data-deliver', false);

    $this->post("/kitchen/day/2026-12-03/sites/{$first}/deliver")->assertRedirect('/kitchen');
    $this->get('/kitchen')->assertSee('配達完了 1/2');
    $this->post("/kitchen/day/2026-12-03/sites/{$second}/deliver");
    // 押し直しても増えない
    $this->post("/kitchen/day/2026-12-03/sites/{$second}/deliver")->assertRedirect('/kitchen');
    $this->get('/kitchen')->assertSee('配達完了 2/2')->assertDontSee('data-deliver', false);

    expect(DB::table('audit_logs')->where('action', 'like', 'service_day.%')->orderBy('id')->pluck('action')->all())
        ->toBe(['service_day.accepted', 'service_day.cooked', 'service_day.delivered', 'service_day.delivered']);
});

it('順を飛ばした操作は断り、次の段へ進んだ後は前の段を取り消せない', function (): void {
    progressAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->item, 2]], $this->sites[0]);
    $site = $this->sites[0]->id;

    $this->post('/kitchen/day/2026-12-03/cook')->assertSessionHas('notice.tone', 'alert');
    $this->post("/kitchen/day/2026-12-03/sites/{$site}/deliver")->assertSessionHas('notice.tone', 'alert');
    $this->post('/kitchen/day/2026-12-03/accept');
    $this->post('/kitchen/day/2026-12-03/cook')->assertSessionHas('notice.tone', 'ok');
    $this->post('/kitchen/day/2026-12-03/accept', ['undo' => 1])->assertSessionHas('notice.tone', 'alert');
    $this->post("/kitchen/day/2026-12-03/sites/{$site}/deliver")->assertSessionHas('notice.tone', 'ok');
    $this->post('/kitchen/day/2026-12-03/cook', ['undo' => 1])->assertSessionHas('notice.tone', 'alert');

    // 後の段から順に取り消せる
    $this->post("/kitchen/day/2026-12-03/sites/{$site}/deliver", ['undo' => 1]);
    $this->post('/kitchen/day/2026-12-03/cook', ['undo' => 1]);
    $this->post('/kitchen/day/2026-12-03/accept', ['undo' => 1])->assertSessionHas('notice.tone', 'ok');
    $day = DB::table('service_days')->first();

    expect([$day?->accepted_at, $day?->cooked_at])->toBe([null, null])
        ->and(DB::table('kitchen_deliveries')->count())->toBe(0);
});

it('知らせの「取り消す」で、押した物を 1 つだけ戻せる。断ったときは「取り消す」を出さない', function (): void {
    foreach ($this->sites as $site) {
        progressAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->item, 2]], $site);
    }
    [$first, $second] = [$this->sites[0], $this->sites[1]];
    // 画面の知らせから [字, 取り消すの送り先] を読む
    $toast = function (): array {
        $dom = HTMLDocument::createFromString((string) $this->get('/kitchen')->assertOk()->getContent(), LIBXML_NOERROR);

        return [trim((string) $dom->querySelector('.toast > .grow')?->textContent), $dom->querySelector('.toast form')?->getAttribute('action')];
    };

    $this->post('/kitchen/day/2026-12-03/cook');
    expect($toast())->toBe(['画面が古くなっていました。今の様子を見て、もう一度押してください', null]);

    $this->post('/kitchen/day/2026-12-03/accept');
    [, $undo] = $toast();
    $this->post((string) $undo);
    expect($toast())->toBe(['「承知しました」を取り消しました', null])
        ->and(DB::table('service_days')->value('accepted_at'))->toBeNull();

    $this->post('/kitchen/day/2026-12-03/accept');
    $this->post('/kitchen/day/2026-12-03/cook');
    [, $undo] = $toast();
    $this->post((string) $undo);
    expect(DB::table('service_days')->value('cooked_at'))->toBeNull();

    $this->post('/kitchen/day/2026-12-03/cook');
    $this->post("/kitchen/day/2026-12-03/sites/{$first->id}/deliver");
    expect($toast()[0])->toBe($first->name.'に届けました');
    $this->post("/kitchen/day/2026-12-03/sites/{$second->id}/deliver");
    [$text, $undo] = $toast();
    expect($text)->toBe('全部の配達が終わりました');
    $this->post((string) $undo);
    expect(DB::table('kitchen_deliveries')->pluck('site_id')->all())->toBe([$first->id]);
});

it('締切の前の日は承知できず、今日でない日は作り終えたにできず、届けない現場・ほかの店の日・無い日は 404', function (): void {
    progressAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->item, 2]], $this->sites[0]);
    $this->get('/kitchen/tomorrow')->assertDontSee('data-progress', false);
    $this->post('/kitchen/day/2026-12-04/accept')->assertSessionHas('notice.tone', 'alert');
    $this->post('/kitchen/day/2026-12-04/cook')->assertRedirect('/kitchen/tomorrow')->assertSessionHas('notice.tone', 'alert');
    $this->post('/kitchen/day/2026-13-45/accept')->assertNotFound();

    progressAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->item, 2]], $this->sites[0]);
    $this->post("/kitchen/day/2026-12-03/sites/{$this->sites[1]->id}/deliver")->assertNotFound();

    $other = Kitchen::factory()->create();
    progressAddOrder($other, '2026-12-07', 'PAID', [[MenuItem::factory()->create(['kitchen_id' => $other->id]), 1]]);
    $this->post('/kitchen/day/2026-12-07/accept')->assertNotFound();

    // 店の分け: 同じ現場に今日届けるのがほかの店だけなら、作り終えた後でも 404
    progressAddOrder($other, '2026-12-03', 'PAID', [[MenuItem::factory()->create(['kitchen_id' => $other->id]), 1]], $this->sites[1]);
    $this->post('/kitchen/day/2026-12-03/accept');
    $this->post('/kitchen/day/2026-12-03/cook')->assertSessionHas('notice.tone', 'ok');
    $this->post("/kitchen/day/2026-12-03/sites/{$this->sites[1]->id}/deliver")->assertNotFound();
    expect(DB::table('kitchen_deliveries')->count())->toBe(0);

    // 締切の後なら、前の日のうちに「明日」から承知できる
    $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'UTC'));
    $this->get('/kitchen/tomorrow')->assertSee('data-accept', false);
    $this->post('/kitchen/day/2026-12-04/accept')->assertRedirect('/kitchen/tomorrow')->assertSessionHas('notice.tone', 'ok');

    // 日をまたいだ古い画面から押したら、今日へ戻して知らせる
    $this->travelTo(CarbonImmutable::parse('2026-12-04 01:00:00', 'UTC'));
    $this->followingRedirects()->post('/kitchen/day/2026-12-03/cook', ['undo' => 1])->assertSee('画面が古くなっていました');
});
