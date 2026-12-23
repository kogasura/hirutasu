<?php

declare(strict_types=1);

// 助けの関数を、このファイルだけの名前空間に置く（Pest は全部の試験のファイルを 1 つのプロセスで読む）。

namespace Tests\Feature\Console\CutoffDispatchTest;

use App\Mail\AlertMail;
use App\Mail\Kitchen\DayOrdersMail;
use App\Models\Kitchen;
use App\Models\MenuItem;
use App\Models\Seller;
use App\Models\Site;
use App\Models\SiteQr;
use App\Services\Order\CutoffDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
| 締めと発注の知らせ（設計書 §6-4 S-1・§12-2・K-14）。hirutasu:cutoff を artisan で回す。
| お弁当の日は 2026-12-23（水）、締切は当日 9:00（JST）＝ 2026-12-23 00:00（UTC）。宛先は example.test だけを使う。
*/

const SERVICE_DATE = '2026-12-23';

const CUTOFF = '2026-12-23 00:00:00.000000';

/**
 * JST の字の時刻へ時計を合わせる。
 */
function at(string $jst): void
{
    test()->travelTo(CarbonImmutable::parse($jst, 'Asia/Tokyo')->utc());
}

/**
 * 店とお弁当の日（締切は当日 9:00 JST）を作る。お弁当の日の id を返す。
 */
function cutoffDay(Kitchen $kitchen, string $date = SERVICE_DATE, string $cutoff = CUTOFF): int
{
    return DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => $date,
        'cutoff_at' => $cutoff,
        'created_at' => '2026-12-20 00:00:00.000000',
        'updated_at' => '2026-12-20 00:00:00.000000',
    ]);
}

/**
 * 注文を 1 件足す。PAID なら受取番号（記号 $code と通し番号）を振る。明細は [品目, 数] の一覧。
 *
 * @param  list<array{0: MenuItem, 1: int}>  $lines
 * @param  array<string, mixed>  $overrides  注文の列
 */
function cutoffOrder(int $dayId, Kitchen $kitchen, Site $site, string $status, array $lines, ?string $code = null, array $overrides = []): void
{
    if (! SiteQr::query()->where('site_id', $site->id)->where('kitchen_id', $kitchen->id)->exists()) {
        SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
    }

    $paid = $status === 'PAID';
    $receiptNo = $paid ? ((int) DB::table('orders')->where('service_day_id', $dayId)->max('receipt_no')) + 1 : null;
    $seq = $paid && $code !== null
        ? ((int) DB::table('orders')->where('site_id', $site->id)->where('kitchen_id', $kitchen->id)->max('receipt_seq')) + 1
        : null;

    $orderId = DB::table('orders')->insertGetId([
        'service_day_id' => $dayId,
        'site_id' => $site->id,
        'kitchen_id' => $kitchen->id,
        'status' => $status,
        'receipt_no' => $receiptNo,
        'receipt_code' => $seq === null ? null : $code,
        'receipt_seq' => $seq,
        'paid_at' => $paid ? '2026-12-22 03:00:00.000000' : null,
        'hold_expires_at' => '2026-12-22 03:10:00.000000',
        'checkout_session_id' => 'cs_test_cutoff_'.Str::random(12),
        'livemode' => false,
        'amount' => 1300,
        'site_name_snapshot' => $site->name,
        'site_prefecture_snapshot' => $site->prefecture,
        'site_address_snapshot' => $site->address,
        'seller_id' => Seller::factory()->create()->id,
        'stripe_account_id' => 'acct_1TestAccount',
        'access_token_hash' => hash('sha256', Str::random(16)),
        'notice_consent_version' => '2026-12-01',
        'created_at' => '2026-12-22 03:00:00.000000',
        'updated_at' => '2026-12-22 03:00:00.000000',
        ...$overrides,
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
            'created_at' => '2026-12-22 03:00:00.000000',
        ]);
    }
}

function dayStatus(int $dayId): mixed
{
    return DB::table('service_days')->where('id', $dayId)->value('status');
}

function mailStatus(int $dayId): mixed
{
    return DB::table('dispatches')->where('service_day_id', $dayId)->value('mail_status');
}

beforeEach(function (): void {
    config(['hirutasu.alert_email' => 'alert@example.test', 'hirutasu.operator_notify_email' => 'ops@example.test']);
    $this->kitchen = Kitchen::factory()->create(['name' => '見本弁当', 'notify_email' => 'kitchen@example.test']);
    $this->karaage = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '唐揚げ弁当']);
    $this->nori = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => 'のり弁']);
    $this->east = Site::factory()->create(['name' => '東の現場', 'prefecture' => 20, 'address' => '木曽郡木曽町福島 1']);
    $this->west = Site::factory()->create(['name' => '西の現場', 'prefecture' => 20, 'address' => '木曽郡木曽町新開 2']);
    $this->day = cutoffDay($this->kitchen);
});

it('締切ちょうどに日を締め、店へ合計・品目・現場ごとの受取番号を 1 通だけ送り、DISPATCHED にする', function (): void {
    Mail::fake();
    cutoffOrder($this->day, $this->kitchen, $this->east, 'PAID', [[$this->karaage, 2]], 'A');
    cutoffOrder($this->day, $this->kitchen, $this->east, 'PAID', [[$this->nori, 1]], 'A');
    cutoffOrder($this->day, $this->kitchen, $this->west, 'PAID', [[$this->karaage, 1], [$this->nori, 1]], 'B');
    // 数えない: 期限切れと見本の注文
    cutoffOrder($this->day, $this->kitchen, $this->west, 'EXPIRED', [[$this->nori, 4]]);
    cutoffOrder($this->day, $this->kitchen, $this->west, 'PAID', [[$this->karaage, 7]], 'C', ['stripe_account_id' => CutoffDispatcher::SAMPLE_STRIPE_ACCOUNT]);
    at('2026-12-23 09:00:00');

    $this->artisan('hirutasu:cutoff')->expectsOutputToContain('締めた 1 日・送った 1 通')->assertSuccessful();

    Mail::assertSent(DayOrdersMail::class, 1);
    Mail::assertSent(DayOrdersMail::class, function (DayOrdersMail $mail): bool {
        $mail->assertHasSubject('【ひるたす】ご注文 12/23（水）分・合計 5 食');
        $mail->assertSeeInOrderInText([
            '見本弁当 御中',
            '12/23（水）分のご注文が確定しました。',
            '合計 5 食',
            '・唐揚げ弁当 × 3',
            '・のり弁 × 2',
            '【東の現場】',
            '長野県木曽郡木曽町福島 1',
            '小計 3 食',
            'A-0001 唐揚げ弁当×2',
            'A-0002 のり弁×1',
            '【西の現場】',
            '小計 2 食',
            'B-0001 唐揚げ弁当×1、のり弁×1',
            route('kitchen.home'),
        ], false);
        $mail->assertDontSeeInText('C-000');
        $mail->assertDontSeeInText('円');

        return $mail->hasTo('kitchen@example.test') && $mail->hasBcc('ops@example.test') && count($mail->to) === 1 && $mail->cc === [];
    });
    Mail::assertNothingQueued();

    expect(dayStatus($this->day))->toBe('DISPATCHED')
        ->and(mailStatus($this->day))->toBe('SENT')
        ->and(DB::table('dispatches')->where('service_day_id', $this->day)->value('dispatched_at'))->toBe('2026-12-23 00:00:00.000000');

    $audits = DB::table('audit_logs')->where('target_type', 'service_day')->orderBy('id')->get(['action', 'actor_type', 'metadata']);
    expect($audits->pluck('action')->all())->toBe(['service_day.closed', 'service_day.dispatched'])
        ->and($audits->pluck('actor_type')->unique()->all())->toBe(['CRON'])
        ->and(json_decode((string) $audits[0]->metadata, true))->toEqual(['detail' => ['orders' => 3, 'meals' => 5, 'sampleOrders' => 1]])
        ->and((string) $audits->pluck('metadata')->implode(''))->not->toContain('@');
});

it('もう一度回しても、1 分後に回しても、二重に送らない', function (): void {
    Mail::fake();
    cutoffOrder($this->day, $this->kitchen, $this->east, 'PAID', [[$this->karaage, 1]], 'A');
    at('2026-12-23 09:00:00');

    $this->artisan('hirutasu:cutoff')->assertSuccessful();
    $this->artisan('hirutasu:cutoff')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('hirutasu:cutoff')->assertSuccessful();

    Mail::assertSentCount(1);
    expect(DB::table('dispatches')->count())->toBe(1);
});

it('締切の 1 秒前は締めない。PENDING が残っていれば締切から 20 分まで待ち、20 分ちょうどで締めて送る', function (): void {
    Mail::fake();
    cutoffOrder($this->day, $this->kitchen, $this->east, 'PAID', [[$this->karaage, 1]], 'A');
    cutoffOrder($this->day, $this->kitchen, $this->east, 'PENDING', [[$this->nori, 1]]);

    at('2026-12-23 08:59:59');
    $this->artisan('hirutasu:cutoff')->assertSuccessful();
    at('2026-12-23 09:19:59');
    $this->artisan('hirutasu:cutoff')->expectsOutputToContain('待つ 1 日')->assertSuccessful();

    Mail::assertNothingSent();
    expect(dayStatus($this->day))->toBe('OPEN')
        ->and(DB::table('dispatches')->count())->toBe(0);

    at('2026-12-23 09:20:00');
    $this->artisan('hirutasu:cutoff')->assertSuccessful();

    Mail::assertSent(DayOrdersMail::class, fn (DayOrdersMail $mail): bool => $mail->total === 1);
    expect(dayStatus($this->day))->toBe('DISPATCHED');
});

it('店ごとに、その店の注文だけを、その店の宛先へ 1 通ずつ、間を 0.6 秒空けて送る', function (): void {
    Mail::fake();
    Sleep::fake();
    $other = Kitchen::factory()->create(['name' => '別の店', 'notify_email' => 'other@example.test']);
    $otherItem = MenuItem::factory()->create(['kitchen_id' => $other->id, 'name' => '幕の内弁当']);
    $otherDay = cutoffDay($other);
    cutoffOrder($this->day, $this->kitchen, $this->east, 'PAID', [[$this->karaage, 1]], 'A');
    cutoffOrder($otherDay, $other, $this->east, 'PAID', [[$otherItem, 2]], 'Z');
    at('2026-12-23 09:00:00');

    $this->artisan('hirutasu:cutoff')->assertSuccessful();

    Mail::assertSent(DayOrdersMail::class, 2);
    Mail::assertSent(DayOrdersMail::class, fn (DayOrdersMail $mail): bool => $mail->hasTo('kitchen@example.test')
        && ! $mail->hasTo('other@example.test') && $mail->total === 1 && ! str_contains($mail->render(), '幕の内弁当'));
    Mail::assertSent(DayOrdersMail::class, fn (DayOrdersMail $mail): bool => $mail->hasTo('other@example.test')
        && ! $mail->hasTo('kitchen@example.test') && $mail->total === 2 && ! str_contains($mail->render(), '唐揚げ弁当'));
    // 時計は止めてあるので、2 通目の前に 0.6 秒をまるごと待つ（Resend の件数の上限）
    Sleep::assertSequence([Sleep::for(600_000)->microseconds()]);
});

it('数える注文が無い日（:dataset）は締めて SKIPPED にし、メールを送らない', function (string $status, array $overrides): void {
    Mail::fake();
    cutoffOrder($this->day, $this->kitchen, $this->east, $status, [[$this->karaage, 1]], 'A', $overrides);
    at('2026-12-23 09:00:00');

    $this->artisan('hirutasu:cutoff')->expectsOutputToContain('注文が無く送らなかった 1 日')->assertSuccessful();

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    expect(dayStatus($this->day))->toBe('CLOSED')
        ->and(mailStatus($this->day))->toBe('SKIPPED');
})->with([
    '期限切れだけ' => ['EXPIRED', []],
    '見本の注文だけ' => ['PAID', ['stripe_account_id' => CutoffDispatcher::SAMPLE_STRIPE_ACCOUNT]],
]);

it('お弁当の日が昨日の日は、候補に入れず、送らずアラートも出さない', function (): void {
    Mail::fake();
    $yesterday = cutoffDay($this->kitchen, '2026-12-22', '2026-12-22 00:00:00.000000');
    cutoffOrder($yesterday, $this->kitchen, $this->east, 'PAID', [[$this->karaage, 1]], 'A');
    at('2026-12-23 08:00:00');

    $this->artisan('hirutasu:cutoff')->assertSuccessful();

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    expect(dayStatus($yesterday))->toBe('OPEN')
        ->and(DB::table('dispatches')->count())->toBe(0);
});

it('お弁当の日の正午を過ぎた日は、送らず OPEN のまま残し、アラートを 1 回だけ出す', function (): void {
    Mail::fake();
    cutoffOrder($this->day, $this->kitchen, $this->east, 'PAID', [[$this->karaage, 1]], 'A');
    at('2026-12-23 12:00:00');

    $this->artisan('hirutasu:cutoff')->expectsOutputToContain('送れる時を過ぎた 1 日')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('hirutasu:cutoff')->assertSuccessful();

    Mail::assertNothingSent();
    Mail::assertQueued(AlertMail::class, 1);
    Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('alert@example.test')
        && str_contains($mail->alertSubject, "店 {$this->kitchen->id}・2026-12-23"));
    expect(dayStatus($this->day))->toBe('OPEN')
        ->and(mailStatus($this->day))->toBe('TOO_LATE');
});

it('送れなかった日は FAILED にしてアラートを 1 回だけ出し、送り直さない。UNKNOWN のまま 15 分を過ぎた日も FAILED にしてアラートを 1 回出す', function (): void {
    // 送り手は本物（array）。宛先の形を誤らせて、送るときに例外を起こす。アラートはキューに積まれた物を見る
    Queue::fake();
    $this->kitchen->forceFill(['notify_email' => 'taro..yamada@example.test'])->save();
    cutoffOrder($this->day, $this->kitchen, $this->east, 'PAID', [[$this->karaage, 1]], 'A');

    // 15 分前に送り始めて止まった、別の店の日
    $other = Kitchen::factory()->create();
    $stuck = cutoffDay($other);
    DB::table('service_days')->where('id', $stuck)->update(['status' => 'CLOSED']);
    DB::table('dispatches')->insert([
        'service_day_id' => $stuck,
        'kitchen_id' => $other->id,
        'mail_status' => 'UNKNOWN',
        'attempted_at' => '2026-12-23 00:05:00.000000',
        'created_at' => '2026-12-23 00:05:00.000000',
        'updated_at' => '2026-12-23 00:05:00.000000',
    ]);
    at('2026-12-23 09:20:00');

    $this->artisan('hirutasu:cutoff')->expectsOutputToContain('失敗 1 件')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('hirutasu:cutoff')->assertSuccessful();

    expect(dayStatus($this->day))->toBe('CLOSED')
        ->and(mailStatus($this->day))->toBe('FAILED')
        ->and(dayStatus($stuck))->toBe('CLOSED')
        ->and(mailStatus($stuck))->toBe('FAILED');

    $alerts = [];
    Queue::assertPushed(SendQueuedMailable::class, function (SendQueuedMailable $job) use (&$alerts): bool {
        if ($job->mailable instanceof AlertMail) {
            $alerts[] = $job->mailable->alertSubject.$job->mailable->alertBody;
        }

        return true;
    });
    sort($alerts);
    expect($alerts)->toHaveCount(2)
        ->and($alerts[0])->toStartWith('発注の知らせが送れたか分かりません（店 '.$other->id)
        ->and($alerts[1])->toStartWith('発注の知らせを送れませんでした（店 '.$this->kitchen->id)
        ->and(implode('', $alerts))->not->toContain('taro..yamada');
});
