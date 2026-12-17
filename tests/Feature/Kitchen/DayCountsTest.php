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
 * @param  Site|null  $site  現場（null なら新しく作る）
 */
function dayCountsAddOrder(Kitchen $kitchen, string $date, string $status, array $lines, ?Site $site = null): void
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
 * 明日の画面の品目ごとの [品名, 数] の一覧（上から・メニューの並び順）。
 *
 * @return list<array{0: string, 1: string}>
 */
function dayCountsTomorrowLines(HTMLDocument $dom): array
{
    $lines = [];

    foreach ($dom->querySelectorAll('[data-items] [data-item-row]') as $li) {
        $lines[] = [trim((string) $li->querySelector('.name')?->textContent), trim((string) $li->querySelector('.count')?->textContent)];
    }

    return $lines;
}

/**
 * 今日の画面の品目ごとの [品名, 数, 上限の字（無ければ null）] の一覧（上から・メニューの並び順）。
 *
 * @return list<array{0: string, 1: string, 2: string|null}>
 */
function dayCountsTodayLines(HTMLDocument $dom): array
{
    $lines = [];

    foreach ($dom->querySelectorAll('[data-today-items] [data-item-row]') as $li) {
        $limit = $li->querySelector('[data-item-limit]');
        $lines[] = [
            trim((string) $li->querySelector('.name')?->textContent),
            trim((string) $li->querySelector('.count')?->textContent),
            $limit === null ? null : trim($limit->textContent),
        ];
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
    it('今日の支払い済みの数は、文脈の店の PAID の明細だけを足し、締切の後は「確定」で、注文のある品目だけを品名と数で出す', function (): void {
        // 上限があっても、締切の後は上限と残りを出さない。注文の無い品目は出さない
        $this->karaage->forceFill(['daily_limit' => 10])->save();
        MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '幕の内弁当']);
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

        // 今日の締切（12/2 12:00）は過ぎている
        expect(dayCountsText($dom, '[data-today-paid]'))->toBe('4食')
            ->and(dayCountsText($dom, '[data-today] .k-day__when'))->toBe('今日のお弁当')
            ->and(dayCountsText($dom, '[data-today] .k-day__date'))->toBe('12/3（木）')
            ->and(dayCountsText($dom, '[data-today-service]'))->toBe('確定')
            ->and($dom->querySelector('[data-today-service]')?->getAttribute('class'))->toBe('state state--fixed')
            ->and($dom->querySelector('[data-today] .k-day__cutoff'))->toBeNull()
            ->and(dayCountsText($dom, '#today-paid-label'))->toBe('今日の注文の数（確定）')
            ->and(dayCountsText($dom, '[data-today-cols] .grow'))->toBe('品目')
            ->and(dayCountsText($dom, '[data-today-cols] > span:last-child'))->toBe('注文')
            ->and((string) $dom->body?->textContent)->not->toContain('よその幕の内弁当')
            ->and(dayCountsTodayLines($dom))->toBe([['唐揚げ弁当', '3食', null], ['焼き鮭弁当', '1食', null]]);
    });

    it('締切が今日の店は、締切の前に「受付中」と締切の時刻・「今日の注文予定の数」・上限と残りを出す', function (): void {
        $this->kitchen->forceFill(['cutoff_days_before' => 0, 'cutoff_minute' => 720])->save();
        $this->karaage->forceFill(['daily_limit' => 5])->save();
        $this->sake->forceFill(['daily_limit' => 1])->save();
        // 今日の行の締切は今日の 12:00（JST）。注文を足す前に作る
        DB::table('service_days')->insert([
            'kitchen_id' => $this->kitchen->id,
            'service_date' => '2026-12-03',
            'cutoff_at' => '2026-12-03 03:00:00.000000',
            'created_at' => '2026-12-01 00:00:00.000000',
            'updated_at' => '2026-12-01 00:00:00.000000',
        ]);

        // 注文が無くても 0 食を出し、品目ごとは出さない
        $empty = dayCountsDom('/kitchen');
        expect(dayCountsText($empty, '[data-today-paid]'))->toBe('0食')
            ->and($empty->querySelector('[data-today-items]'))->toBeNull();

        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 3], [$this->sake, 1]]);

        $dom = dayCountsDom('/kitchen');

        expect(dayCountsText($dom, '[data-today-service]'))->toBe('受付中')
            ->and($dom->querySelector('[data-today-service]')?->getAttribute('class'))->toBe('state state--open')
            ->and(dayCountsText($dom, '[data-today-cutoff]'))->toBe('12/3（木）12:00')
            ->and(dayCountsText($dom, '#today-paid-label'))->toBe('今日の注文予定の数')
            ->and(dayCountsText($dom, '[data-today-cols] > span:last-child'))->toBe('注文予定')
            ->and(dayCountsText($dom, '[data-today-paid]'))->toBe('4食')
            ->and(dayCountsTodayLines($dom))->toBe([['唐揚げ弁当', '3食', '上限 5 食・残り 2 食'], ['焼き鮭弁当', '1食', '上限 1 食・売り切れ']]);
    });

    it('休業日の今日は「お休み」で数と品目ごとを出さず、払い済みの注文があれば数を出す', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-03']);

        $dom = dayCountsDom('/kitchen');

        expect(dayCountsText($dom, '[data-today-service]'))->toBe('お休み')
            ->and($dom->querySelector('[data-today-service]')?->getAttribute('class'))->toBe('state')
            ->and($dom->querySelector('[data-today] .k-day__cutoff'))->toBeNull()
            ->and($dom->querySelector('[data-today-paid]'))->toBeNull()
            ->and($dom->querySelector('[data-today-items]'))->toBeNull();

        // 休みにした後に支払いが届いた日。数が見える所はここだけなので出す
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PAID', [[$this->karaage, 2]]);

        $paid = dayCountsDom('/kitchen');

        expect(dayCountsText($paid, '[data-today-service]'))->toBe('お休み')
            ->and(dayCountsText($paid, '[data-today-paid]'))->toBe('2食')
            ->and(dayCountsTodayLines($paid))->toBe([['唐揚げ弁当', '2食', null]]);
    });
});

describe('明日', function (): void {
    it('支払い済みの数は、文脈の店の PAID の明細だけを品目ごとに足す', function (): void {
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
            // 締切の前は「注文予定」（後は「確定」の字。下の試験）
            ->and(dayCountsText($dom, '#next-paid'))->toBe('明日の注文予定の数')
            ->and(dayCountsText($dom, '[data-items-cols] .grow'))->toBe('品目・上限')
            ->and(dayCountsText($dom, '[data-items-cols] > span:last-child'))->toBe('注文予定')
            ->and((string) $dom->body?->textContent)->not->toContain('よその幕の内弁当')
            ->and(dayCountsTomorrowLines($dom))->toBe([['唐揚げ弁当', '3食'], ['焼き鮭弁当', '1食']]);
    });

    it('締切（12:00）ちょうどからは、同じ日を「確定」と「注文の数（確定）」で出す（受付終了を過ぎた日も飛ばさない）', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PAID', [[$this->karaage, 2], [$this->sake, 1]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PENDING', [[$this->sake, 5]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'UTC'));

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next] .k-day__date'))->toBe('12/4（金）')
            ->and(dayCountsText($dom, '[data-next] .k-day__when'))->toBe('明日のお弁当')
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('確定')
            ->and($dom->querySelector('[data-next-state]')?->getAttribute('class'))->toBe('state state--fixed')
            ->and(dayCountsText($dom, '#next-paid'))->toBe('明日の注文の数（確定）')
            ->and(dayCountsText($dom, '[data-items-cols] > span:last-child'))->toBe('注文')
            ->and(dayCountsText($dom, '[data-next-cutoff]'))->toBe('12/3（木）12:00')
            // 言葉は「締切」の 1 つだけ。受付終了は ⓘ に書く（D-67）
            ->and((string) $dom->querySelector('[data-next]')?->textContent)->not->toContain('受付終了')
            ->and((string) $dom->querySelector('[data-next] .tip-box')?->textContent)->toBe('新しい注文は締切の 15 分前まで。締切の後は数が変わりません')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('3食')
            ->and(dayCountsTomorrowLines($dom))->toBe([['唐揚げ弁当', '2食'], ['焼き鮭弁当', '1食']]);
    });

    it('行の無い日の締切は店の決まり（当日 9:00）で出し、その前は「受付中」（D-67）', function (): void {
        $this->kitchen->forceFill(['cutoff_days_before' => 0, 'cutoff_minute' => 540])->save();

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next-cutoff]'))->toBe('12/4（金）09:00')
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('受付中');
    });

    it('営業しない曜日でも PAID の注文がある日（D-45）は、締切の後に「確定」で出す', function (): void {
        // 金曜 12/4 の 13:00（JST）。土曜 12/5 は営業しない曜日だが、PAID の注文がある
        dayCountsAddOrder($this->kitchen, '2026-12-05', 'PAID', [[$this->sake, 3]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-04 04:00:00', 'UTC'));

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-next] .k-day__date'))->toBe('12/5（土）')
            ->and(dayCountsText($dom, '[data-next] .k-day__when'))->toBe('明日のお弁当')
            ->and(dayCountsText($dom, '[data-next-state]'))->toBe('確定')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('3食');
    });
});

describe('掲載中でない店', function (): void {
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
            ->and(dayCountsText($today, '[data-today] .k-day__date'))->toBe('12/3（木）')
            ->and(dayCountsText($today, '[data-today-service]'))->toBe('確定')
            ->and(dayCountsText($today, '[data-today-paid]'))->toBe('2食');

        $tomorrow = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($tomorrow, '[data-paid-notice]'))->toBe($paidNotice)
            ->and($tomorrow->querySelector('[data-unlisted]'))->toBeNull()
            ->and(dayCountsText($tomorrow, '[data-next] .k-day__date'))->toBe('12/4（金）')
            ->and(dayCountsText($tomorrow, '[data-next-state]'))->toBe('受付中')
            ->and(dayCountsText($tomorrow, '[data-next-cutoff]'))->toBe('12/3（木）12:00')
            ->and(dayCountsText($tomorrow, '[data-next-total]'))->toBe('5食')
            ->and(dayCountsTomorrowLines($tomorrow))->toBe([['唐揚げ弁当', '2食'], ['焼き鮭弁当', '3食']]);

        // 締切（12:00）からは同じ日を「確定」で出す
        $this->travelTo(CarbonImmutable::parse('2026-12-03 03:00:00', 'UTC'));

        expect(dayCountsText(dayCountsDom('/kitchen/tomorrow'), '[data-next-state]'))->toBe('確定');
    })->with([
        '止められている' => [['status' => KitchenStatus::Suspended, 'suspended_at' => CarbonImmutable::parse('2026-12-02 00:00:00', 'UTC')], 'お店は止められていますが、払い済みの注文があります'],
    ]);

    it('止められている店の明日は、営業する曜日でも払い済みの注文が無い日を飛ばし、PAID の注文がある最初の日（営業しない曜日も）を出す', function (): void {
        // 12/4（金）は PENDING だけ。12/5（土）は営業しない曜日だが PAID がある。12/7（月）にも PAID がある
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PENDING', [[$this->karaage, 4]]);
        dayCountsAddOrder($this->kitchen, '2026-12-05', 'PAID', [[$this->sake, 3]]);
        dayCountsAddOrder($this->kitchen, '2026-12-07', 'PAID', [[$this->karaage, 1]]);
        // ほかの店の PAID の注文（12/4）では選ばない
        dayCountsAddOrder($this->otherKitchen, '2026-12-04', 'PAID', [[$this->otherItem, 9]]);
        StateWrites::run(fn (): bool => $this->kitchen->forceFill(['status' => KitchenStatus::Suspended, 'suspended_at' => CarbonImmutable::parse('2026-12-02 00:00:00', 'UTC')])->save());
        $this->actingAs($this->owner->refresh(), 'kitchen');

        $dom = dayCountsDom('/kitchen/tomorrow');

        expect(dayCountsText($dom, '[data-paid-notice]'))->toBe('お店は止められていますが、払い済みの注文があります')
            ->and(dayCountsText($dom, '[data-next] .k-day__date'))->toBe('12/5（土）')
            ->and(dayCountsText($dom, '[data-next-total]'))->toBe('3食');
    });

    it('止められている店に、払い済みの注文が無い（PENDING だけ）ときは、今日と明日に日と数を出さず、店の状態の字だけを出す', function (): void {
        dayCountsAddOrder($this->kitchen, '2026-12-03', 'PENDING', [[$this->karaage, 2]]);
        dayCountsAddOrder($this->kitchen, '2026-12-04', 'PENDING', [[$this->sake, 3]]);
        // ほかの店の PAID の注文では出さない
        dayCountsAddOrder($this->otherKitchen, '2026-12-03', 'PAID', [[$this->otherItem, 9]]);
        dayCountsAddOrder($this->otherKitchen, '2026-12-04', 'PAID', [[$this->otherItem, 9]]);
        StateWrites::run(fn (): bool => $this->kitchen->forceFill(['status' => KitchenStatus::Suspended, 'suspended_at' => CarbonImmutable::parse('2026-12-02 00:00:00', 'UTC')])->save());
        $this->actingAs($this->owner->refresh(), 'kitchen');

        foreach (['/kitchen', '/kitchen/tomorrow'] as $path) {
            $dom = dayCountsDom($path);

            expect(dayCountsText($dom, '[data-unlisted]'))->toBe('お店は止められています')
                ->and($dom->querySelector('[data-paid-notice]'))->toBeNull()
                ->and($dom->querySelector('[data-today]'))->toBeNull()
                ->and($dom->querySelector('[data-next]'))->toBeNull()
                ->and($dom->querySelector('[data-next-total]'))->toBeNull()
                ->and($dom->querySelector('[data-next-none]'))->toBeNull()
                ->and((string) $dom->body?->textContent)->not->toContain('締切')
                ->and((string) $dom->body?->textContent)->not->toContain('12/4（金）');
        }
    });
});

it('今日と明日に、配達先ごとの食数・地図のリンク・注文（受取番号・品目）を出し、未払いとほかの店の注文は出さない', function (string $path, string $date): void {
    $kitchen = Kitchen::factory()->create([
        'status' => KitchenStatus::Approved,
        'approved_via' => ApprovedVia::Auto,
        'published_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'),
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
    ]);
    $owner = KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]);
    $karaage = MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'name' => '唐揚げ弁当']);
    $nori = MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'name' => 'のり弁当']);
    $tunnel = Site::factory()->create(['name' => 'トンネルの現場', 'address' => '木曽町福島 1-1']);
    $bridge = Site::factory()->create(['name' => '橋の現場', 'address' => '木曽町新開 2-2']);

    dayCountsAddOrder($kitchen, $date, 'PAID', [[$karaage, 2], [$nori, 1]], $tunnel);
    dayCountsAddOrder($kitchen, $date, 'PAID', [[$nori, 4]], $bridge);
    dayCountsAddOrder($kitchen, $date, 'PAID', [[$karaage, 1]], $tunnel);
    dayCountsAddOrder($kitchen, $date, 'PENDING', [[$karaage, 9]], $bridge);

    // 記号を持つ注文は「A-0007」、D-80 より前の注文は「No.0003」の形で出す
    DB::table('orders')->where('site_id', $tunnel->id)->where('receipt_no', 1)->update(['receipt_code' => 'A', 'receipt_seq' => 7]);

    // 同じ現場に届ける、ほかの店の注文
    $other = Kitchen::factory()->create();
    dayCountsAddOrder($other, $date, 'PAID', [[MenuItem::factory()->create(['kitchen_id' => $other->id, 'name' => 'よその弁当']), 7]], $tunnel);

    $this->travelTo(CarbonImmutable::parse('2026-12-03 01:00:00', 'UTC'));
    $this->actingAs($owner, 'kitchen');
    $rows = [];
    $destinations = [];

    foreach (dayCountsDom($path)->querySelectorAll('[data-site-row]') as $row) {
        $orders = [];

        foreach ($row->querySelectorAll('[data-site-order]') as $order) {
            $orders[] = preg_replace('/\s+/u', ' ', trim($order->textContent));
        }

        $rows[] = [$row->querySelector('h3')?->textContent, $row->querySelector('.k-site__address')?->textContent, trim((string) $row->querySelector('.count')?->textContent), trim((string) $row->querySelector('.k-site__bags')?->textContent), $orders];
        parse_str((string) parse_url((string) $row->querySelector('a[data-site-map]')?->getAttribute('href'), PHP_URL_QUERY), $query);
        $destinations[] = $query['destination'] ?? null;
    }

    expect($rows)->toBe([
        ['トンネルの現場', '木曽町福島 1-1', '4食', '2 袋', ['A-0007 唐揚げ弁当 × 2 のり弁当 × 1', 'No.0003 唐揚げ弁当 × 1']],
        ['橋の現場', '木曽町新開 2-2', '4食', '1 袋', ['No.0002 のり弁当 × 4']],
    ])->and($destinations)->toBe(['東京都木曽町福島 1-1', '東京都木曽町新開 2-2']);
})->with([
    '今日' => ['/kitchen', '2026-12-03'],
    '明日' => ['/kitchen/tomorrow', '2026-12-04'],
]);
