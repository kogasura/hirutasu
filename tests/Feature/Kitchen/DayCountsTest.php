<?php

declare(strict_types=1);

use App\Domain\Kitchen\BusinessWeekdays;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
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
| 弁当屋の「今日」（/kitchen）と「明日」（/kitchen/tomorrow）に出す、お弁当の日と支払い済みの数（設計書 §13-2・K-10・D-52）。
| 数えるのは文脈の店の PAID の注文の明細だけ。PENDING・EXPIRED・CANCELED と、ほかの店の注文は数えない。
| 今は JST の 2026-12-03（木）10:00（UTC 01:00）。店は月〜金に営業する。
| 明日（12/4 金）の締切は JST 12/3 12:00（UTC 03:00）、受付終了は 11:45（UTC 02:45）。
| お弁当の日と注文の行は DB に直に足す（factory はまだ無い）。
*/

/**
 * その店のその日にお弁当の日（無ければ作る・締切は前日 12:00 JST）と、status の注文を 1 件足す。明細は [品目, 数] の一覧。
 *
 * @param  list<array{0: MenuItem, 1: int}>  $lines
 */
function dayCountsAddOrder(Kitchen $kitchen, string $date, string $status, array $lines): void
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

    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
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

/**
 * GET の 200 の応答の HTML を読む。
 */
function dayCountsDom(string $path): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get($path)->assertOk()->getContent(), LIBXML_NOERROR);
}

/**
 * 明日の画面の品目ごとの [品名, 数] の一覧（上から）。
 *
 * @return list<array{0: string, 1: string}>
 */
function dayCountsTomorrowLines(HTMLDocument $dom): array
{
    $lines = [];

    foreach ($dom->querySelectorAll('[data-next-lines] li') as $li) {
        $lines[] = [trim((string) $li->querySelector('.name')?->textContent), trim((string) $li->querySelector('.count')?->textContent)];
    }

    return $lines;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 01:00:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->karaage = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '唐揚げ弁当']);
    $this->sake = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '焼き鮭弁当']);

    $this->otherKitchen = Kitchen::factory()->create(['business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits()]);
    $this->otherItem = MenuItem::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'name' => 'よその幕の内弁当']);

    $this->actingAs($this->owner, 'kitchen');
});

describe('今日', function (): void {
    it('営業する曜日の今日は「お弁当の日」で、支払い済みの数は 0 食から出す', function (): void {
        $dom = dayCountsDom('/kitchen');

        expect(trim((string) $dom->querySelector('[data-today] .kakegami .day')?->textContent))->toBe('12/3（木）')
            ->and(trim((string) $dom->querySelector('[data-today-service]')?->textContent))->toBe('お弁当の日')
            ->and(trim((string) $dom->querySelector('[data-today-paid]')?->textContent))->toBe('0食');
    });

    it('今日の支払い済みの数は、文脈の店の PAID の明細だけを足す', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 2], [$this->sake, 1]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 1]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PENDING', [[$this->karaage, 5]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'CANCELED', [[$this->karaage, 7]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'EXPIRED', [[$this->sake, 4]]);
        // 別の日とほかの店の注文は数えない
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->sake, 6]]);
        dayCountsAddOrder($this->otherKitchen, '2026-12-03', 'PAID', [[$this->otherItem, 9]]);

        $dom = dayCountsDom('/kitchen');

        expect(trim((string) $dom->querySelector('[data-today-paid]')?->textContent))->toBe('4食');
    });

    it('休業日の今日は「お休み」', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-03']);

        expect(trim((string) dayCountsDom('/kitchen')->querySelector('[data-today-service]')?->textContent))->toBe('お休み');
    });

    it('ほかの店の休業日では「お休み」にしない', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-12-03']);

        expect(trim((string) dayCountsDom('/kitchen')->querySelector('[data-today-service]')?->textContent))->toBe('お弁当の日');
    });

    it('営業しない曜日の今日は「お休み」。ただし :dataset の注文がある日は「お弁当の日」（D-45）', function (string $status, string $expected): void {
        $this->kitchen->forceFill(['business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3])->toBits()])->save();
        dayCountsAddOrder($this->kitchen, '2026-12-03', $status, [[$this->karaage, 1]]);

        $this->actingAs($this->owner->refresh(), 'kitchen');

        expect(trim((string) dayCountsDom('/kitchen')->querySelector('[data-today-service]')?->textContent))->toBe($expected);
    })->with([
        'PAID' => ['PAID', 'お弁当の日'],
        'PENDING' => ['PENDING', 'お弁当の日'],
        'EXPIRED だけ' => ['EXPIRED', 'お休み'],
        'CANCELED だけ' => ['CANCELED', 'お休み'],
    ]);

    it('ほかの店の注文では、営業しない曜日の今日を「お弁当の日」にしない', function (): void {
        $this->kitchen->forceFill(['business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3])->toBits()])->save();
        dayCountsAddOrder($this->otherKitchen, '2026-12-03', 'PAID', [[$this->otherItem, 1]]);

        $this->actingAs($this->owner->refresh(), 'kitchen');

        expect(trim((string) dayCountsDom('/kitchen')->querySelector('[data-today-service]')?->textContent))->toBe('お休み');
    });

    it('作る作業の画面への入口（M4）は置かない', function (): void {
        $this->get('/kitchen')->assertOk()
            ->assertDontSee('この数で作ります')
            ->assertDontSee('/kitchen/day/', false);
    });
});

describe('明日', function (): void {
    it('ログインしていないと /kitchen/login へ戻す', function (): void {
        auth('kitchen')->logout();

        $this->get('/kitchen/tomorrow')->assertRedirect('/kitchen/login');
    });

    it('次のお弁当の日（受付中の最初の日）と、受付終了・締切を JST で出す', function (): void {
        $dom = dayCountsDom('/kitchen/tomorrow');

        expect($dom->querySelector('h1')?->textContent)->toBe('明日')
            ->and(trim((string) $dom->querySelector('[data-next] .kakegami .day')?->textContent))->toBe('12/4（金）')
            ->and(trim((string) $dom->querySelector('[data-next] .kakegami .when')?->textContent))->toBe('明日')
            ->and(trim((string) $dom->querySelector('[data-next-ordering-ends]')?->textContent))->toBe('12/3（木）11:45')
            ->and(trim((string) $dom->querySelector('[data-next-cutoff]')?->textContent))->toBe('12/3（木）12:00')
            ->and(trim((string) $dom->querySelector('[data-next-total]')?->textContent))->toBe('0食')
            ->and($dom->querySelector('[data-next-lines]'))->toBeNull()
            ->and($dom->querySelector('[data-next-none]'))->toBeNull();
    });

    it('支払い済みの数は、文脈の店の PAID の明細だけを品目ごとに足し、多い順に出す', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->sake, 1], [$this->karaage, 2]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 1]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PENDING', [[$this->sake, 5]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'CANCELED', [[$this->sake, 7]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'EXPIRED', [[$this->sake, 4]]);
        // 今日の注文と、ほかの店の同じ日の注文は数えない
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->sake, 8]]);
        dayCountsAddOrder($this->otherKitchen, '2026-12-04', 'PAID', [[$this->otherItem, 9]]);

        $response = $this->get('/kitchen/tomorrow')->assertOk()->assertDontSee('よその幕の内弁当');
        $dom = HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);

        expect(trim((string) $dom->querySelector('[data-next-total]')?->textContent))->toBe('4食')
            ->and(dayCountsTomorrowLines($dom))->toBe([['唐揚げ弁当', '3食'], ['焼き鮭弁当', '1食']]);
    });

    it('受付終了（11:45）ちょうどを過ぎたら、次の受付中の日（土日を飛ばして 12/7 月）を出す', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 2]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 02:45:00', 'UTC'));

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(trim((string) $dom->querySelector('[data-next] .kakegami .day')?->textContent))->toBe('12/7（月）')
            // 明日・あさってでなければ呼び方は出さない
            ->and($dom->querySelector('[data-next] .kakegami .when'))->toBeNull()
            ->and(trim((string) $dom->querySelector('[data-next-ordering-ends]')?->textContent))->toBe('12/6（日）11:45')
            ->and(trim((string) $dom->querySelector('[data-next-total]')?->textContent))->toBe('0食');
    });

    it('受付終了の 1 秒前は、まだ明日を出す', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-03 02:44:59', 'UTC'));

        expect(trim((string) dayCountsDom('/kitchen/tomorrow')->querySelector('[data-next] .kakegami .day')?->textContent))->toBe('12/4（金）');
    });

    it('休業日の明日は飛ばして、次の受付中の日を出す', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(trim((string) $dom->querySelector('[data-next] .kakegami .day')?->textContent))->toBe('12/7（月）');
    });

    it('受付中の日が無ければ「次のお弁当の日はまだありません」だけを出す', function (): void {
        $this->kitchen->forceFill(['business_weekdays' => 0])->save();
        $this->actingAs($this->owner->refresh(), 'kitchen');

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(trim((string) $dom->querySelector('[data-next-none]')?->textContent))->toBe('次のお弁当の日はまだありません')
            ->and($dom->querySelector('[data-next]'))->toBeNull()
            ->and($dom->querySelector('[data-next-total]'))->toBeNull();
    });

    it('M4 の操作（この数で作ります）は置かず、form も持たない', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 2]]);

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect($dom->querySelectorAll('form')->length)->toBe(0)
            ->and((string) $dom->body?->textContent)->not->toContain('この数で作ります');
    });
});
