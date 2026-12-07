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
| 注文のある日の休業日（設計書 D-45・M3 の計画 A-17）を、オーナーの組の HTTP で確かめる。
| PAID か PENDING の注文がある日は休業日にできない。祝日をまとめて入れる口は、その日を飛ばして残りを入れ、飛ばした数を知らせる。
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

describe('1 日を休業日にする', function (): void {
    it(':dataset の注文がある日は休業日にせず、断る文を出し、行も監査も書かない', function (string $status): void {
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'EXPIRED');
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', $status);

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1'])
            ->assertRedirect(route('kitchen.closures', ['month' => '2026-12']))
            ->assertSessionHas('notice', [
                'for' => 'closure-2026-12-04',
                'text' => '12月4日は注文があるので休業日にできません',
                'undo' => null,
                'tone' => 'alert',
            ]);

        expect(closuresWithOrdersDates($this->kitchen))->toBe([])
            ->and(closuresWithOrdersAudits())->toBe([]);

        // 月表では、その日の切り替えの下に断る文を出し、切り替えは外れたまま
        $dom = HTMLDocument::createFromString((string) $this->get('/kitchen/closures?month=2026-12')->assertStatus(200)->getContent(), LIBXML_NOERROR);
        $day = $dom->querySelector('li[data-date="2026-12-04"]');

        expect(trim((string) $day?->querySelector('.notice.notice--alert')?->textContent))->toBe('12月4日は注文があるので休業日にできません')
            ->and($day?->querySelector('input[type="checkbox"][name="closed"]')?->hasAttribute('checked'))->toBeFalse();
    })->with([
        'PAID' => ['PAID'],
        'PENDING' => ['PENDING'],
    ]);

    it('お弁当の日の行があっても、注文が取消と期限切れだけなら休業日にできる', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'CANCELED');
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'EXPIRED');

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1'])
            ->assertSessionHas('notice.text', '12月4日を休業日にしました');

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2026-12-04'])
            ->and(array_column(closuresWithOrdersAudits(), 0))->toBe(['kitchen.day_closed']);
    });

    it('ほかの店の同じ日の注文では断らない', function (): void {
        closuresWithOrdersAdd($this->otherKitchen, '2026-12-04', 'PAID');

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1'])
            ->assertSessionHas('notice.text', '12月4日を休業日にしました');

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2026-12-04']);
    });

    it('注文のある日の前と後の営業日は休業日にできる', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'PAID');

        // 12-04 は金曜。後の営業日は 12-07（月）
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-03', 'closed' => '1']);
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-07', 'closed' => '1']);

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2026-12-03', '2026-12-07']);
    });

    it('もう休業日の日は、注文があっても押し直しとして扱い、外すこともできる', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'PAID');

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '12月4日を休業日にしました' && $notice['undo'] === null);

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '0'])
            ->assertSessionHas('notice.text', '12月4日を営業日に戻しました');

        expect(closuresWithOrdersDates($this->kitchen))->toBe([])
            ->and(array_column(closuresWithOrdersAudits(), 0))->toBe(['kitchen.day_exception_removed']);
    });

    it('営業日に戻した後に注文が入ったら、取り消す（休業日に戻す）も断る', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-04']);

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '0']);
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'PENDING');

        $this->post(route('kitchen.closures.toggle', ['date' => '2026-12-04', 'closed' => 1]))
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

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-05', 'closed' => '1'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['text'] === '12月5日は注文があるので休業日にできません' && $notice['undo'] === null);

        expect(KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole()->only(['id', 'is_open']))->toBe(['id' => $row->id, 'is_open' => true])
            ->and(closuresWithOrdersAudits())->toBe([]);
    })->with([
        'PAID' => ['PAID'],
        'PENDING' => ['PENDING'],
    ]);

    it('注文がある日でも、毎週は休みの日を営業にはできる', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2026-12-05', 'PAID');

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-05', 'closed' => '0'])
            ->assertSessionHas('notice.text', '12月5日を営業日に戻しました');

        expect(KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole()->is_open)->toBeTrue()
            ->and(array_column(closuresWithOrdersAudits(), 0))->toBe(['kitchen.day_opened']);
    });
});

describe('祝日をまとめて休業日にする', function (): void {
    it('注文のある日を飛ばして残りを入れ、飛ばした数を知らせ、入れた数だけ監査に書く', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2027-05-04', 'PAID');

        $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
            ->assertRedirect(route('kitchen.closures', ['month' => '2027-05']))
            ->assertSessionHas('notice', [
                'for' => 'closure-holidays',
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

        $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
            ->assertSessionHas('notice', [
                'for' => 'closure-holidays',
                'text' => '注文のある 2 日は休業日にできません',
                'undo' => null,
                'tone' => 'alert',
            ]);

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2027-05-03'])
            ->and(closuresWithOrdersAudits())->toBe([]);

        // 口は残る（注文のある日はまだ休業日でない）。断る文は口の下に出す
        $dom = HTMLDocument::createFromString((string) $this->get('/kitchen/closures?month=2027-05')->assertStatus(200)->getContent(), LIBXML_NOERROR);

        expect(trim((string) $dom->querySelector('form[action="'.route('kitchen.closures.holidays').'"] + .notice.notice--alert')?->textContent))
            ->toBe('注文のある 2 日は休業日にできません');
    });

    it('取消と期限切れの注文だけの日と、ほかの店の注文の日は飛ばさない', function (): void {
        closuresWithOrdersAdd($this->kitchen, '2027-05-03', 'CANCELED');
        closuresWithOrdersAdd($this->kitchen, '2027-05-04', 'EXPIRED');
        closuresWithOrdersAdd($this->otherKitchen, '2027-05-05', 'PAID');

        $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
            ->assertSessionHas('notice.text', '祝日を 3 日、休業日にしました');

        expect(closuresWithOrdersDates($this->kitchen))->toBe(['2027-05-03', '2027-05-04', '2027-05-05'])
            ->and(closuresWithOrdersDates($this->otherKitchen))->toBe([]);
    });
});

describe('営業する曜日を外す', function (): void {
    it('注文のある日の曜日を外しても断らず保存し、その日のお弁当の日と注文は触らない', function (): void {
        // 12-04 は金曜。金曜を外す
        closuresWithOrdersAdd($this->kitchen, '2026-12-04', 'PAID');
        $before = [
            DB::table('service_days')->where('kitchen_id', $this->kitchen->id)->get()->map(fn ($row): array => (array) $row)->all(),
            DB::table('orders')->where('kitchen_id', $this->kitchen->id)->get()->map(fn ($row): array => (array) $row)->all(),
        ];

        $this->from('/kitchen/shop')->put('/kitchen/shop', [
            'name' => 'おんたけ弁当',
            'notify_email' => 'order@ontake.example.jp',
            'prefecture' => '20',
            'address' => '木曽郡木曽町福島 1-2',
            'phone' => '0264-12-3456',
            'hours' => '6:00〜14:00',
            'closed_days_text' => '金曜・土曜・日曜',
            'intro' => '木曽のお米で作ります。',
            'business_weekdays' => ['1', '2', '3', '4'],
        ])
            ->assertRedirect(route('kitchen.shop'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('notice.text', '保存しました');

        expect(Kitchen::query()->findOrFail($this->kitchen->id)->business_weekdays)->toBe(15)
            ->and([
                DB::table('service_days')->where('kitchen_id', $this->kitchen->id)->get()->map(fn ($row): array => (array) $row)->all(),
                DB::table('orders')->where('kitchen_id', $this->kitchen->id)->get()->map(fn ($row): array => (array) $row)->all(),
            ])->toBe($before)
            ->and(closuresWithOrdersDates($this->kitchen))->toBe([]);
    });
});
