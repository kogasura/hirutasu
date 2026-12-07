<?php

declare(strict_types=1);

use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Kitchen\KitchenStatus;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
| 弁当屋の「今日」（/kitchen）と「明日」（/kitchen/tomorrow）に出す、お弁当の日と支払い済みの数（設計書 §13-2・K-10・D-52）。
| 数えるのは文脈の店の PAID の注文の明細だけ。PENDING・EXPIRED・CANCELED と、ほかの店の注文は数えない。
| 今は JST の 2026-12-03（木）10:00（UTC 01:00）。店は掲載中（始めていて、公開している）で、月〜金に営業する。
| 明日（12/4 金）の締切は JST 12/3 12:00（UTC 03:00）、受付終了は 11:45（UTC 02:45）。
| 明日の画面は、今日より後の最初のお弁当の日を、締切の前は「受付中」、締切の後は「確定」として出す。
| 掲載中でない店は、公開していない店と止められている店だけ、払い済みの注文がある日を字を添えて出す。払い済みの注文が無ければ（始める前の店はいつも）店の状態の字だけを出す。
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
 * セレクタに当たる最初の要素の字（前後の空白を除く）。無ければ空。
 */
function dayCountsText(HTMLDocument $dom, string $selector): string
{
    return trim((string) $dom->querySelector($selector)?->textContent);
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
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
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

        expect(dayCountsText($dom, '[data-today] .kakegami .day'))->toBe('12/3（木）')
            ->and(dayCountsText($dom, '[data-today-service]'))->toBe('お弁当の日')
            ->and(dayCountsText($dom, '[data-today-paid]'))->toBe('0食');
    });

    it('今日の支払い済みの数は、文脈の店の PAID の明細だけを足す', function (): void {
        // ほかの店の注文は数えない。お弁当の日の行を先に作り、店の絞りが抜けたら落ちる並びにする
        dayCountsAddOrder($this->otherKitchen, '2026-12-03', 'PAID', [[$this->otherItem, 9]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 2], [$this->sake, 1]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 1]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PENDING', [[$this->karaage, 5]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'CANCELED', [[$this->karaage, 7]]);
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'EXPIRED', [[$this->sake, 4]]);
        // 別の日の注文は数えない
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->sake, 6]]);

        $dom = dayCountsDom('/kitchen');

        expect(dayCountsText($dom, '[data-today-paid]'))->toBe('4食');
    });

    it('UTC 15:00（JST の次の日の 0:00）からは、JST の日付（12/4）を今日にする', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 2]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->sake, 3]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 15:00:00', 'UTC'));

        $dom = dayCountsDom('/kitchen');

        expect(dayCountsText($dom, '[data-today] .kakegami .day'))->toBe('12/4（金）')
            ->and(dayCountsText($dom, '[data-today-paid]'))->toBe('3食');
    });

    it('休業日の今日は「お休み」', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-03']);

        expect(dayCountsText(dayCountsDom('/kitchen'), '[data-today-service]'))->toBe('お休み');
    });

    it('営業しない曜日でも、臨時営業の今日は「お弁当の日」（D-63）', function (): void {
        // 12/3 は木曜。月〜水だけにして、12/3 を臨時営業にする
        $this->kitchen->forceFill(['business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3])->toBits()])->save();
        KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-03']);
        $this->actingAs($this->owner->refresh(), 'kitchen');

        expect(dayCountsText(dayCountsDom('/kitchen'), '[data-today-service]'))->toBe('お弁当の日');
    });

    it('ほかの店の休業日では「お休み」にしない', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-12-03']);

        expect(dayCountsText(dayCountsDom('/kitchen'), '[data-today-service]'))->toBe('お弁当の日');
    });

    it('営業しない曜日の今日は「お休み」。ただし :dataset の注文がある日は「お弁当の日」（D-45）', function (string $status, string $expected): void {
        $this->kitchen->forceFill(['business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3])->toBits()])->save();
        dayCountsAddOrder($this->kitchen, '2026-12-03', $status, [[$this->karaage, 1]]);

        $this->actingAs($this->owner->refresh(), 'kitchen');

        expect(dayCountsText(dayCountsDom('/kitchen'), '[data-today-service]'))->toBe($expected);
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

        expect(dayCountsText(dayCountsDom('/kitchen'), '[data-today-service]'))->toBe('お休み');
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

    it('次のお弁当の日と、受付終了・締切を JST で出し、締切の前は「受付中」の「いまの数」にする', function (): void {
        $dom = dayCountsDom('/kitchen/tomorrow');

        expect($dom->querySelector('h1')?->textContent)->toBe('明日')
            ->and(dayCountsText($dom, '[data-next] .kakegami .day'))->toBe('12/4（金）')
            ->and(dayCountsText($dom, '[data-next] .kakegami .when'))->toBe('明日')
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('受付中')
            ->and(dayCountsText($dom, '#next-paid'))->toBe('いまの数')
            ->and(dayCountsText($dom, '[data-next-ordering-ends]'))->toBe('12/3（木）11:45')
            ->and(dayCountsText($dom, '[data-next-cutoff]'))->toBe('12/3（木）12:00')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('0食')
            ->and($dom->querySelector('[data-next-lines]'))->toBeNull()
            ->and($dom->querySelector('[data-next-none]'))->toBeNull();
    });

    it('支払い済みの数は、文脈の店の PAID の明細だけを品目ごとに足し、多い順に出す', function (): void {
        // ほかの店の同じ日の注文は数えない。お弁当の日の行を先に作り、店の絞りが抜けたら落ちる並びにする
        dayCountsAddOrder($this->otherKitchen, '2026-12-04', 'PAID', [[$this->otherItem, 9]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->sake, 1], [$this->karaage, 2]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 1]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PENDING', [[$this->sake, 5]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'CANCELED', [[$this->sake, 7]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'EXPIRED', [[$this->sake, 4]]);
        // 今日の注文は数えない
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->sake, 8]]);

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next-total]'))->toBe('4食')
            ->and((string) $dom->body?->textContent)->not->toContain('よその幕の内弁当')
            ->and(dayCountsTomorrowLines($dom))->toBe([['唐揚げ弁当', '3食'], ['焼き鮭弁当', '1食']]);
    });

    it('受付終了（11:45）を過ぎても締切（12:00）の前は、同じ日を「受付中」で出す', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 2]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 02:59:59', 'UTC'));

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next] .kakegami .day'))->toBe('12/4（金）')
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('受付中')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('2食');
    });

    it('締切（12:00）ちょうどからは、同じ日を「確定」の「合計」で出す（受付終了を過ぎた日も飛ばさない）', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 2], [$this->sake, 1]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PENDING', [[$this->sake, 5]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'UTC'));

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next] .kakegami .day'))->toBe('12/4（金）')
            ->and(dayCountsText($dom, '[data-next] .kakegami .when'))->toBe('明日')
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('確定')
            ->and($dom->querySelector('[data-next-state]')?->getAttribute('class'))->toBe('state state--fixed')
            ->and(dayCountsText($dom, '#next-paid'))->toBe('合計')
            ->and(dayCountsText($dom, '[data-next-cutoff]'))->toBe('12/3（木）12:00')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('3食')
            ->and(dayCountsTomorrowLines($dom))->toBe([['唐揚げ弁当', '2食'], ['焼き鮭弁当', '1食']]);
    });

    it('お弁当の日になったら（JST 12/4 0:00）、営業しない土日をはさんで次の日（12/7 月）を「受付中」で出す', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 2]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 15:00:00', 'UTC'));

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next] .kakegami .day'))->toBe('12/7（月）')
            // 明日・あさってでなければ呼び方は出さない
            ->and($dom->querySelector('[data-next] .kakegami .when'))->toBeNull()
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('受付中')
            ->and(dayCountsText($dom, '[data-next-ordering-ends]'))->toBe('12/6（日）11:45')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('0食');
    });

    it('営業しない曜日でも PAID の注文がある日（D-45）は、締切の後に「確定」で出す', function (): void {
        // 金曜 12/4 の 13:00（JST）。土曜 12/5 は営業しない曜日だが、PAID の注文がある
        dayCountsAddOrder($this->kitchen, '2026-12-05', 'PAID', [[$this->sake, 3]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-04 04:00:00', 'UTC'));

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next] .kakegami .day'))->toBe('12/5（土）')
            ->and(dayCountsText($dom, '[data-next] .kakegami .when'))->toBe('明日')
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('確定')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('3食');
    });

    it('休業日の明日と営業しない土日をはさんで、次のお弁当の日（12/7 月）を出す（締切の前と後の両方）', function (string $nowUtc): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);
        $this->travelTo(CarbonImmutable::parse($nowUtc, 'UTC'));

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next] .kakegami .day'))->toBe('12/7（月）')
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('受付中');
    })->with([
        '12/4 の締切の前' => ['2026-12-03 01:00:00'],
        '12/4 の締切の後' => ['2026-12-03 03:00:00'],
    ]);

    it('次のお弁当の日は文脈の店で決める（ほかの店の休業日で飛ばさず、ほかの店の注文で営業しない曜日を選ばない）', function (): void {
        // ほかの店の休業日（12/4）では、文脈の店の 12/4 を飛ばさない
        KitchenClosure::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-12-04']);

        expect(dayCountsText(dayCountsDom('/kitchen/tomorrow'), '[data-next] .kakegami .day'))->toBe('12/4（金）');

        // 文脈の店が 12/4 を休むとき、ほかの店の土曜（12/5）の PAID の注文では 12/5 を選ばず、月曜（12/7）を出す
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);
        dayCountsAddOrder($this->otherKitchen, '2026-12-05', 'PAID', [[$this->otherItem, 3]]);

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next] .kakegami .day'))->toBe('12/7（月）')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('0食');
    });

    it('臨時休業の明日（12/4 金）をはさみ、臨時営業の土曜（12/5）を次のお弁当の日にする（D-63）', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);
        KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-05']);

        expect(dayCountsText(dayCountsDom('/kitchen/tomorrow'), '[data-next] .kakegami .day'))->toBe('12/5（土）');
    });

    it('お弁当の日が無ければ「次のお弁当の日はまだありません」だけを出す', function (): void {
        $this->kitchen->forceFill(['business_weekdays' => 0])->save();
        $this->actingAs($this->owner->refresh(), 'kitchen');

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next-none]'))->toBe('次のお弁当の日はまだありません')
            ->and($dom->querySelector('[data-next]'))->toBeNull()
            ->and($dom->querySelector('[data-next-total]'))->toBeNull();
    });

    it('M4 の操作（この数で作ります）は置かず、form も持たない', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 2]]);

        $dom = dayCountsDom('/kitchen/tomorrow');

        // 右上の店の名前のメニューのログアウトの form（AccountMenuTest）は数えない
        expect($dom->querySelectorAll('main form')->length)->toBe(0)
            ->and((string) $dom->body?->textContent)->not->toContain('この数で作ります');
    });
});

describe('掲載中でない店', function (): void {
    it('始める前の店には、今日と明日にお弁当の日と締切と数を出さず、「:dataset」の字を出す', function (array $state, string $notice): void {
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 2]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->sake, 3]]);
        StateWrites::run(fn (): bool => $this->kitchen->forceFill($state)->save());
        $this->actingAs($this->owner->refresh(), 'kitchen');

        foreach (['/kitchen', '/kitchen/tomorrow'] as $path) {
            $dom = dayCountsDom($path);

            expect(dayCountsText($dom, '[data-unlisted]'))->toBe($notice)
                ->and($dom->querySelector('[data-today]'))->toBeNull()
                ->and($dom->querySelector('[data-next]'))->toBeNull()
                ->and($dom->querySelector('[data-next-total]'))->toBeNull()
                ->and($dom->querySelector('[data-next-none]'))->toBeNull()
                ->and((string) $dom->body?->textContent)->not->toContain('締切')
                ->and((string) $dom->body?->textContent)->not->toContain('12/4（金）');
        }
    })->with([
        '始める前' => [['status' => KitchenStatus::Draft, 'approved_via' => null, 'published_at' => null], 'お店を始めると、ここに次のお弁当の日と数が出ます'],
    ]);

    it(':dataset の店でも、今日と明日に PAID の注文があれば、日と締切と数を出し、払い済みの注文があると添える', function (array $state, string $paidNotice): void {
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 2]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->sake, 1], [$this->karaage, 2]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->sake, 2]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PENDING', [[$this->sake, 5]]);
        StateWrites::run(fn (): bool => $this->kitchen->forceFill($state)->save());
        $this->actingAs($this->owner->refresh(), 'kitchen');

        $today = dayCountsDom('/kitchen');

        expect(dayCountsText($today, '[data-paid-notice]'))->toBe($paidNotice)
            ->and($today->querySelector('[data-unlisted]'))->toBeNull()
            ->and(dayCountsText($today, '[data-today] .kakegami .day'))->toBe('12/3（木）')
            ->and(dayCountsText($today, '[data-today-service]'))->toBe('お弁当の日')
            ->and(dayCountsText($today, '[data-today-paid]'))->toBe('2食');

        $tomorrow = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($tomorrow, '[data-paid-notice]'))->toBe($paidNotice)
            ->and($tomorrow->querySelector('[data-unlisted]'))->toBeNull()
            ->and(dayCountsText($tomorrow, '[data-next] .kakegami .day'))->toBe('12/4（金）')
            ->and(dayCountsText($tomorrow, '[data-next-state]'))->toBe('受付中')
            ->and(dayCountsText($tomorrow, '[data-next-cutoff]'))->toBe('12/3（木）12:00')
            ->and(dayCountsText($tomorrow, '[data-next-total]'))->toBe('5食')
            ->and(dayCountsTomorrowLines($tomorrow))->toBe([['焼き鮭弁当', '3食'], ['唐揚げ弁当', '2食']]);

        // 締切（12:00）からは同じ日を「確定」で出す
        $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'UTC'));

        expect(dayCountsText(dayCountsDom('/kitchen/tomorrow'), '[data-next-state]'))->toBe('確定');
    })->with([
        '公開していない' => [['published_at' => null], 'お店は掲載されていませんが、払い済みの注文があります'],
        '止められている' => [['status' => KitchenStatus::Suspended, 'suspended_at' => CarbonImmutable::parse('2026-12-02 00:00:00', 'UTC')], 'お店は止められていますが、払い済みの注文があります'],
    ]);

    it(':dataset の店の明日は、営業する曜日でも払い済みの注文が無い日を飛ばし、PAID の注文がある最初の日（営業しない曜日も）を出す', function (array $state, string $paidNotice): void {
        // 12/4（金）は PENDING だけ。12/5（土）は営業しない曜日だが PAID がある。12/7（月）にも PAID がある
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PENDING', [[$this->karaage, 4]]);
        dayCountsAddOrder($this->kitchen, '2026-12-05', 'PAID', [[$this->sake, 3]]);
        dayCountsAddOrder($this->kitchen, '2026-12-07', 'PAID', [[$this->karaage, 1]]);
        // ほかの店の PAID の注文（12/4）では選ばない
        dayCountsAddOrder($this->otherKitchen, '2026-12-04', 'PAID', [[$this->otherItem, 9]]);
        StateWrites::run(fn (): bool => $this->kitchen->forceFill($state)->save());
        $this->actingAs($this->owner->refresh(), 'kitchen');

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-paid-notice]'))->toBe($paidNotice)
            ->and(dayCountsText($dom, '[data-next] .kakegami .day'))->toBe('12/5（土）')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('3食');
    })->with([
        '公開していない' => [['published_at' => null], 'お店は掲載されていませんが、払い済みの注文があります'],
        '止められている' => [['status' => KitchenStatus::Suspended, 'suspended_at' => CarbonImmutable::parse('2026-12-02 00:00:00', 'UTC')], 'お店は止められていますが、払い済みの注文があります'],
    ]);

    it('公開していない店と止められている店に、払い済みの注文が無いときは、今日と明日に日と数を出さず、店の状態の字だけを出す', function (array $state, string $notice, ?string $status): void {
        if ($status !== null) {
            dayCountsAddOrder($this->kitchen, '2026-12-03', $status, [[$this->karaage, 2]]);
            dayCountsAddOrder($this->kitchen, '2026-12-04', $status, [[$this->sake, 3]]);
        }
        // ほかの店の PAID の注文では出さない
        dayCountsAddOrder($this->otherKitchen, '2026-12-03', 'PAID', [[$this->otherItem, 9]]);
        dayCountsAddOrder($this->otherKitchen, '2026-12-04', 'PAID', [[$this->otherItem, 9]]);
        StateWrites::run(fn (): bool => $this->kitchen->forceFill($state)->save());
        $this->actingAs($this->owner->refresh(), 'kitchen');

        foreach (['/kitchen', '/kitchen/tomorrow'] as $path) {
            $dom = dayCountsDom($path);

            expect(dayCountsText($dom, '[data-unlisted]'))->toBe($notice)
                ->and($dom->querySelector('[data-paid-notice]'))->toBeNull()
                ->and($dom->querySelector('[data-today]'))->toBeNull()
                ->and($dom->querySelector('[data-next]'))->toBeNull()
                ->and($dom->querySelector('[data-next-total]'))->toBeNull()
                ->and($dom->querySelector('[data-next-none]'))->toBeNull()
                ->and((string) $dom->body?->textContent)->not->toContain('締切')
                ->and((string) $dom->body?->textContent)->not->toContain('12/4（金）');
        }
    })->with([
        '公開していない' => [['published_at' => null], 'お店は掲載されていません'],
        '止められている' => [['status' => KitchenStatus::Suspended, 'suspended_at' => CarbonImmutable::parse('2026-12-02 00:00:00', 'UTC')], 'お店は止められています'],
    ])->with([
        '注文なし' => [null],
        'PENDING だけ' => ['PENDING'],
        'EXPIRED だけ' => ['EXPIRED'],
        'CANCELED だけ' => ['CANCELED'],
    ]);
});
