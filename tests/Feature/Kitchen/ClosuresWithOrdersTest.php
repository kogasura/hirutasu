<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Time\JstDate;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\Scopes\KitchenScope;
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
| 注文のある日の休み（設計書 D-45・M3 の計画 A-17・D-63）を、オーナーの組の HTTP（日の画面・祝日をまとめて休みにする口）で確かめる。
| PAID か PENDING の注文がある日は休みにできない。祝日をまとめて入れる口は、その日を飛ばして残りを入れ、飛ばした数を知らせる。
| 数えるのは文脈の店の注文だけ。ほかの店の同じ日の注文では断らない。
| 今日は JST の 2026-11-10（UTC では 11-09 の 15:30）。2027-05 の祝日は 05-03・05-04・05-05。
| お弁当の日と注文の行は DB に直に足す（factory はまだ無い）。
*/

/**
 * その店のその日にお弁当の日（無ければ作る）と、status の注文を 1 件足す。
 */
function closuresWithOrdersAdd(Kitchen $kitchen, string $date, string $status): void
{
    $dayId = DB::table('service_days')->where('kitchen_id', $kitchen->id)->where('service_date', $date)->value('id');

    if (! is_int($dayId)) {
        $dayId = DB::table('service_days')->insertGetId([
            'kitchen_id' => $kitchen->id,
            'service_date' => $date,
            'cutoff_at' => '2026-12-01 03:00:00.000000',
            'created_at' => '2026-11-09 00:00:00.000000',
            'updated_at' => '2026-11-09 00:00:00.000000',
        ]);
    }

    $site = Site::factory()->create();
    SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    // PAID と、PAID から取り消した CANCELED は受取番号を持つ（CHECK）
    $receiptNo = in_array($status, ['PAID', 'CANCELED'], true)
        ? ((int) DB::table('orders')->where('service_day_id', $dayId)->max('receipt_no')) + 1
        : null;

    DB::table('orders')->insert([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => $status,
        'receipt_no' => $receiptNo,
        'paid_at' => $status === 'PAID' ? '2026-11-09 01:00:00.000000' : null,
        'hold_expires_at' => '2026-11-09 01:10:00.000000',
        'livemode' => false,
        'amount' => 1300,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => Seller::factory()->create()->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-11-01',
        'created_at' => '2026-11-09 01:00:00.000000',
        'updated_at' => '2026-11-09 01:00:00.000000',
    ]);
}

/**
 * その店の休業日（'Y-m-d' の一覧・日付の順）。
 *
 * @return list<string>
 */
function closuresWithOrdersDates(Kitchen $kitchen): array
{
    return KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)
        ->where('kitchen_id', $kitchen->id)->orderBy('date')->get()
        ->map(fn (KitchenClosure $row): string => JstDate::dateOf($row->date))
        ->values()->all();
}

/**
 * 監査の行の [操作, 人の種類, 人の id, 対象の種類, 対象の id, metadata] の一覧（id の順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: int|null, 3: string|null, 4: string|null, 5: array<string, mixed>|null}>
 */
function closuresWithOrdersAudits(): array
{
    return AuditLog::query()->orderBy('id')->get()
        ->map(fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->actor_id, $log->target_type, $log->target_id, $log->metadata])
        ->all();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 15:30:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create([
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');
});

describe('1 日を休みにする', function (): void {
    it(':dataset の注文がある日は休業日にせず、断る文を出し、行も監査も書かない', function (string $status): void {
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'EXPIRED');
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', $status);

        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '0'])
            ->assertRedirect(route('kitchen.shop.day', ['date' => '2026-12-04']))
            ->assertSessionHas('notice', [
                'for' => 'day',
                'text' => '12月4日は注文があるので休業日にできません',
                'undo' => null,
                'tone' => 'alert',
            ]);

        expect(closuresWithOrdersDates($this->kitchen))->toBe([])
            ->and(closuresWithOrdersAudits())->toBe([]);

        // 日の画面では、断る文と「注文があるので休めません」を出し、切り替えは出さない
        $dom = HTMLDocument::createFromString((string) $this->get('/kitchen/shop/days/2026-12-04')->assertStatus(200)->getContent(), LIBXML_NOERROR);

        expect(trim((string) $dom->querySelector('.notice.notice--alert')?->textContent))->toBe('12月4日は注文があるので休業日にできません')
            ->and(trim((string) $dom->querySelector('[data-no-toggle]')?->textContent))->toBe('注文があるので休めません')
            ->and($dom->querySelector('input[type="checkbox"][name="open"]'))->toBeNull();
    })->with([
        'PAID' => ['PAID'],
        'PENDING' => ['PENDING'],
    ]);

    it('お弁当の日の行があっても、注文が取消と期限切れだけなら休業日にできる', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'CANCELED');
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'EXPIRED');

        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '0'])
            ->assertSessionHas('notice.text', '12月4日を休みにしました');

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2026-12-04'])
            ->and(array_column(closuresWithOrdersAudits(), 0))->toBe(['kitchen.day_closed']);
    });

    it('ほかの店の同じ日の注文では断らない', function (): void {
        closuresWithOrdersAdd($this->otherKitchen, '2026-12-04', 'PAID');

        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '0'])
            ->assertSessionHas('notice.text', '12月4日を休みにしました');

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2026-12-04']);
    });

    it('注文のある日の前と後の営業日は休業日にできる', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'PAID');

        // 12-04 は金曜。後の営業日は 12-07（月）
        $this->post('/kitchen/shop/days/2026-12-03', ['open' => '0']);
        $this->post('/kitchen/shop/days/2026-12-07', ['open' => '0']);

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2026-12-03', '2026-12-07']);
    });

    it('もう休業日の日は、注文があっても押し直しとして扱い、外すこともできる', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'PAID');

        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '0'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '12月4日を休みにしました' && $notice['undo'] === null);

        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '1'])
            ->assertSessionHas('notice.text', '12月4日を営業日にしました');

        expect(closuresWithOrdersDates($this->kitchen))->toBe([])
            ->and(array_column(closuresWithOrdersAudits(), 0))->toBe(['kitchen.day_exception_removed']);
    });

    it('営業日に戻した後に注文が入ったら、取り消す（休業日に戻す）も断る', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);

        $this->post('/kitchen/shop/days/2026-12-04', ['open' => '1']);
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'PENDING');

        $this->post(route('kitchen.shop.day.update', ['date' => '2026-12-04', 'open' => 0]))
            ->assertSessionHas('notice.text', '12月4日は注文があるので休業日にできません');

        expect(closuresWithOrdersDates($this->kitchen))->toBe([])
            ->and(array_column(closuresWithOrdersAudits(), 0))->toBe(['kitchen.day_exception_removed']);
    });
});

describe('臨時営業の日を休みに戻す（D-63）', function (): void {
    it(':dataset の注文がある臨時営業の日は休みに戻さず、断る文を出し、行も監査も変えない', function (string $status): void {
        // 12-05 は土曜（毎週は休み）
        $row = KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-05']);
        closuresWithOrdersAdd($this->kitchen, '2026-12-05', $status);

        $this->post('/kitchen/shop/days/2026-12-05', ['open' => '0'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '12月5日は注文があるので休業日にできません' && $notice['undo'] === null);

        expect(KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole()->only(['id', 'is_open']))->toBe(['id' => $row->id, 'is_open' => true])
            ->and(closuresWithOrdersAudits())->toBe([]);
    })->with([
        'PAID' => ['PAID'],
        'PENDING' => ['PENDING'],
    ]);

    it('毎週は休みの曜日で、注文が残るので受付を続けている日を休みにしようとすると、断る文を出し、行も監査も書かない', function (): void {
        // 12-05 は土曜（毎週は休み）。例外の行は無い
        closuresWithOrdersAdd($this->kitchen, '2026-12-05', 'PAID');

        $this->post('/kitchen/shop/days/2026-12-05', ['open' => '0'])
            ->assertRedirect(route('kitchen.shop.day', ['date' => '2026-12-05']))
            ->assertSessionHas('notice', [
                'for' => 'day',
                'text' => '12月5日は注文があるので休業日にできません',
                'undo' => null,
                'tone' => 'alert',
            ]);

        expect(closuresWithOrdersDates($this->kitchen))->toBe([])
            ->and(closuresWithOrdersAudits())->toBe([]);
    });

    it('注文がある日でも、毎週は休みの日を営業にはできる', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2026-12-05', 'PAID');

        $this->post('/kitchen/shop/days/2026-12-05', ['open' => '1'])
            ->assertSessionHas('notice.text', '12月5日を営業日にしました');

        expect(KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole()->is_open)->toBeTrue()
            ->and(array_column(closuresWithOrdersAudits(), 0))->toBe(['kitchen.day_opened']);
    });
});

describe('祝日をまとめて休みにする', function (): void {
    it('注文のある日を飛ばして残りを入れ、飛ばした数を知らせ、入れた数だけ監査に書く', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2027-05-04', 'PAID');

        $this->post('/kitchen/shop/holidays', ['month' => '2027-05'])
            ->assertRedirect(route('kitchen.shop', ['month' => '2027-05']))
            ->assertSessionHas('notice', [
                'for' => 'holidays',
                'text' => '祝日を 2 日、休業日にしました。注文のある 1 日は休業日にできません',
                'undo' => null,
                'tone' => 'ok',
            ]);

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2027-05-03', '2027-05-05'])
            // JSON の列はキーを並べ替えるので、順を見ない
            ->and(closuresWithOrdersAudits())->toEqual([
                ['kitchen.closure_holidays_added', ActorType::KitchenOwner, $this->owner->id, 'kitchen', (string) $this->kitchen->id, ['detail' => ['month' => '2027-05', 'count' => 2]]],
            ]);
    });

    it('残りの祝日が全部注文のある日なら、何も書かず、飛ばした数を断る色で知らせる', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2027-05-03']);
        // もう休業日の日の注文は数えない
        closuresWithOrdersAdd($this->kitchen, '2027-05-03', 'PAID');
        closuresWithOrdersAdd($this->kitchen, '2027-05-04', 'PENDING');
        closuresWithOrdersAdd($this->kitchen, '2027-05-05', 'PAID');

        $this->post('/kitchen/shop/holidays', ['month' => '2027-05'])
            ->assertSessionHas('notice', [
                'for' => 'holidays',
                'text' => '注文のある 2 日は休業日にできません',
                'undo' => null,
                'tone' => 'alert',
            ]);

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2027-05-03'])
            ->and(closuresWithOrdersAudits())->toBe([]);

        // 口は残る（注文のある日はまだ休業日でない）。断る文は口の下に出す
        $dom = HTMLDocument::createFromString((string) $this->get('/kitchen/shop?month=2027-05')->assertStatus(200)->getContent(), LIBXML_NOERROR);

        expect(trim((string) $dom->querySelector('form[action="'.route('kitchen.shop.holidays').'"] + .notice.notice--alert')?->textContent))
            ->toBe('注文のある 2 日は休業日にできません');
    });

    it('取消と期限切れの注文だけの日と、ほかの店の注文の日は飛ばさない', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2027-05-03', 'CANCELED');
        closuresWithOrdersAdd($this->kitchen, '2027-05-04', 'EXPIRED');
        closuresWithOrdersAdd($this->otherKitchen, '2027-05-05', 'PAID');

        $this->post('/kitchen/shop/holidays', ['month' => '2027-05'])
            ->assertSessionHas('notice.text', '祝日を 3 日、休業日にしました');

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2027-05-03', '2027-05-04', '2027-05-05'])
            ->and(closuresWithOrdersDates($this->otherKitchen))->toBe([]);
    });
});

describe('毎週の休みに足す', function (): void {
    it('注文のある日の曜日を休みにしても断らず保存し、その日のお弁当の日と注文は触らず、カレンダーでは営業のまま出す（D-45）', function (): void {
        // 12-04 は金曜。金曜を外す
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'PAID');
        $before = [
            DB::table('service_days')->where('kitchen_id', $this->kitchen->id)->get()->map(fn ($row): array => (array) $row)->all(),
            DB::table('orders')->where('kitchen_id', $this->kitchen->id)->get()->map(fn ($row): array => (array) $row)->all(),
        ];

        $this->put('/kitchen/shop/weekdays', ['closed_weekdays' => ['5', '6', '7']])
            ->assertRedirect(route('kitchen.shop.weekdays'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('notice.text', '保存しました');

        expect(Kitchen::query()->findOrFail($this->kitchen->id)->business_weekdays)->toBe(15)
            ->and([
                DB::table('service_days')->where('kitchen_id', $this->kitchen->id)->get()->map(fn ($row): array => (array) $row)->all(),
                DB::table('orders')->where('kitchen_id', $this->kitchen->id)->get()->map(fn ($row): array => (array) $row)->all(),
            ])->toBe($before)
            ->and(closuresWithOrdersDates($this->kitchen))->toBe([]);

        // ログインの組が持つ店の行を読み直す
        $dom = HTMLDocument::createFromString((string) $this->actingAs($this->owner->refresh(), 'kitchen')->get('/kitchen/shop?month=2026-12')->assertStatus(200)->getContent(), LIBXML_NOERROR);
        $friday = $dom->querySelector('a[data-date="2026-12-04"]');
        expect($friday?->getAttribute('class'))->toContain('is-open')
            // 日ごとの例外ではないので、印を付けない
            ->and($friday?->querySelector('.k-cal__mark'))->toBeNull()
            ->and($dom->querySelector('a[data-date="2026-12-11"]')?->getAttribute('class'))->toContain('is-closed');
    });
});
