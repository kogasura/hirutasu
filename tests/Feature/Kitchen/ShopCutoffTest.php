<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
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
| 注文の締切（D-67・計画 docs/plan/shop-cutoff.md の C-4〜C-8）を、オーナーの組の HTTP で確かめる。
| お店の画面の「注文の締切」のカードと、締切を編集する画面（/kitchen/shop/cutoff）と、保存（PUT）。
| 今は JST の 2026-12-08（火）10:00。店は月〜金に営業する（factory の既定）。次のお弁当の日は 12/9（水）。
| お弁当の日と注文の行は DB に直に足す（factory はまだ無い）。
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 01:00:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当']);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->actingAs($this->owner, 'kitchen');
});

/**
 * その店のその日にお弁当の日を足し、id を返す。status を渡すと、その状態の注文を 1 件足す。
 */
function shopCutoffDay(Kitchen $kitchen, string $date, string $cutoffAt, ?string $orderStatus = null): int
{
    $dayId = DB::table('service_days')->insertGetId([
        'kitchen_id' => $kitchen->id,
        'service_date' => $date,
        'cutoff_at' => $cutoffAt,
        'created_at' => '2026-12-01 00:00:00.000000',
        'updated_at' => '2026-12-01 00:00:00.000000',
    ]);

    if ($orderStatus !== null) {
        $site = Site::factory()->create();
        SiteQr::factory()->create(['site_id' => $site->id, 'kitchen_id' => $kitchen->id]);
        DB::table('orders')->insert([
            'service_day_id' => $dayId,
            'site_id' => $site->id,
            'kitchen_id' => $kitchen->id,
            'status' => $orderStatus,
            // PAID は受取番号を持つ（CHECK）
            'receipt_no' => $orderStatus === 'PAID' ? 1 : null,
            'paid_at' => $orderStatus === 'PAID' ? '2026-12-07 01:00:00.000000' : null,
            'hold_expires_at' => '2026-12-07 01:10:00.000000',
            'livemode' => false,
            'amount' => 1300,
            'site_name_snapshot' => $site->name,
            'site_prefecture_snapshot' => $site->prefecture,
            'site_address_snapshot' => $site->address,
            'seller_id' => Seller::factory()->create()->id,
            'stripe_account_id' => 'acct_1TestAccount',
            'access_token_hash' => hash('sha256', Str::random(16)),
            'notice_consent_version' => '2026-11-01',
            'created_at' => '2026-12-07 01:00:00.000000',
            'updated_at' => '2026-12-07 01:00:00.000000',
        ]);
    }

    return $dayId;
}

/** お弁当の日の行の締切（DB の生の値） */
function shopCutoffAt(int $dayId): string
{
    return (string) DB::table('service_days')->where('id', $dayId)->value('cutoff_at');
}

/** その店の締切の 2 列 */
function shopCutoffRule(Kitchen $kitchen): array
{
    return (array) DB::table('kitchens')->where('id', $kitchen->id)->first(['cutoff_days_before', 'cutoff_minute']);
}

it('お店の画面の「注文の締切」のカードに、決まりと次のお弁当の日の締切を出す', function (array $rule, int $weekdays, string $value, ?string $until): void {
    $this->kitchen->forceFill([...$rule, 'business_weekdays' => $weekdays])->save();

    $dom = HTMLDocument::createFromString((string) $this->get('/kitchen/shop')->assertOk()->getContent(), LIBXML_NOERROR);
    $card = $dom->getElementById('shop-cutoff')?->closest('section');

    expect(trim((string) $card?->querySelector('dt')?->textContent))->toBe('締切')
        ->and($card?->querySelector('.k-cutoff__value')?->textContent)->toBe($value)
        ->and($card?->querySelector('.k-cutoff__until')?->textContent)->toBe($until)
        ->and($card?->querySelector('a')?->getAttribute('href'))->toBe(route('kitchen.shop.cutoff'));
})->with([
    // 次のお弁当の日が今日の次の日なら「あした」を付ける
    '前日 12:00・あした' => [[], 31, '前日 12:00', 'あした 12/9（水）のお弁当は 12/8（火）12:00 まで'],
    // 次のお弁当の日が今日の次の日でなければ日付だけ（金曜だけ営業 → 12/11）
    '2 日前 18:30・日付だけ' => [['cutoff_days_before' => 2, 'cutoff_minute' => 1110], 16, '2 日前 18:30', '12/11（金）のお弁当は 12/9（水）18:30 まで'],
    // 営業する日が無ければ決まりだけ
    '当日 9:00・お弁当の日が無い' => [['cutoff_days_before' => 0, 'cutoff_minute' => 540], 0, '当日 9:00', null],
]);

it('次のお弁当の日に注文があれば、カードと編集する画面の字はその日の行の締切で出し、編集する画面では選んでも変えない', function (): void {
    // 前日 12:00 で受けた注文のある日の後に、当日 9:00 に変えた（行は前の締切のまま・C-4）
    shopCutoffDay($this->kitchen, '2026-12-09', '2026-12-08 03:00:00.000000', 'PAID');
    $this->kitchen->forceFill(['cutoff_days_before' => 0, 'cutoff_minute' => 540])->save();

    $shop = HTMLDocument::createFromString((string) $this->get('/kitchen/shop')->assertOk()->getContent(), LIBXML_NOERROR);
    $card = $shop->getElementById('shop-cutoff')?->closest('section');
    $edit = HTMLDocument::createFromString((string) $this->get('/kitchen/shop/cutoff')->assertOk()->getContent(), LIBXML_NOERROR);
    $until = $edit->querySelector('.cutoff__until');

    expect($card?->querySelector('.k-cutoff__value')?->textContent)->toBe('当日 9:00')
        ->and($card?->querySelector('.k-cutoff__until')?->textContent)->toBe('あした 12/9（水）のお弁当は 12/8（火）12:00 まで')
        ->and($until?->textContent)->toBe('あした 12/9（水）のお弁当は 12/8（火）12:00 まで')
        ->and($until?->hasAttribute('x-text'))->toBeFalse();
});

it('締切を編集する画面に、今の決まりを選んだ radio と、その字を出す', function (): void {
    $this->kitchen->forceFill(['cutoff_days_before' => 0, 'cutoff_minute' => 570])->save();

    $dom = HTMLDocument::createFromString((string) $this->get('/kitchen/shop/cutoff')->assertOk()->getContent(), LIBXML_NOERROR);
    $checked = fn (string $name): array => array_map(
        fn ($input): string => $input->getAttribute('value'),
        iterator_to_array($dom->querySelectorAll('input[name="'.$name.'"][checked]')),
    );
    $days = iterator_to_array($dom->querySelectorAll('input[name="cutoff_days_before"]'));
    $minutes = iterator_to_array($dom->querySelectorAll('input[name="cutoff_minute"]'));

    expect($dom->querySelector('form[action="'.route('kitchen.shop.cutoff.update').'"]'))->not->toBeNull()
        ->and($checked('cutoff_days_before'))->toBe(['0'])
        ->and($checked('cutoff_minute'))->toBe(['570'])
        // 日は 3 つ（字と、次のお弁当の日 12/9 のその日前の日付）。時刻は 6:00〜20:00 の 30 分ごと
        ->and(array_map(fn ($input): array => [$input->getAttribute('value'), $input->getAttribute('data-label'), $input->getAttribute('data-date')], $days))
        ->toBe([['0', '当日', '12/9（水）'], ['1', '前日', '12/8（火）'], ['2', '2 日前', '12/7（月）']])
        ->and(count($minutes))->toBe(29)
        ->and([$minutes[0]->getAttribute('value'), trim((string) $minutes[0]->parentElement?->textContent)])->toBe(['360', '6:00'])
        ->and(end($minutes)->getAttribute('value'))->toBe('1200')
        ->and($dom->querySelector('.limit__value')?->textContent)->toBe('当日 9:30')
        ->and($dom->querySelector('.cutoff__until')?->textContent)->toBe('あした 12/9（水）のお弁当は 12/9（水）9:30 まで');
});

it('保存すると 2 列を書き、注文（PAID か PENDING）の無い今日以降の OPEN の行の締切を焼き直し、監査に 1 行書いてお店の画面へ戻す', function (): void {
    $other = Kitchen::factory()->create();
    $empty = shopCutoffDay($this->kitchen, '2026-12-09', '2026-12-08 03:00:00.000000');
    $paid = shopCutoffDay($this->kitchen, '2026-12-10', '2026-12-09 03:00:00.000000', 'PAID');
    $pending = shopCutoffDay($this->kitchen, '2026-12-11', '2026-12-10 03:00:00.000000', 'PENDING');
    $expired = shopCutoffDay($this->kitchen, '2026-12-14', '2026-12-13 03:00:00.000000', 'EXPIRED');
    $past = shopCutoffDay($this->kitchen, '2026-12-07', '2026-12-06 03:00:00.000000');
    $closed = shopCutoffDay($this->kitchen, '2026-12-15', '2026-12-14 03:00:00.000000');
    DB::table('service_days')->where('id', $closed)->update(['status' => 'CLOSED']);
    $otherDay = shopCutoffDay($other, '2026-12-09', '2026-12-08 03:00:00.000000');

    $this->put('/kitchen/shop/cutoff', ['cutoff_days_before' => '0', 'cutoff_minute' => '540'])
        ->assertRedirect(route('kitchen.shop'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', ['for' => 'cutoff', 'text' => '保存しました', 'undo' => null, 'tone' => 'ok']);

    expect(shopCutoffRule($this->kitchen))->toBe(['cutoff_days_before' => 0, 'cutoff_minute' => 540])
        ->and(shopCutoffRule($other))->toBe(['cutoff_days_before' => 1, 'cutoff_minute' => 720])
        // 注文の無い日と、EXPIRED だけの日は当日 9:00（UTC の 0:00）に直る
        ->and(shopCutoffAt($empty))->toBe('2026-12-09 00:00:00.000000')
        ->and(shopCutoffAt($expired))->toBe('2026-12-14 00:00:00.000000')
        // PAID・PENDING のある日・過ぎた日・OPEN でない日・ほかの店の日は前のまま
        ->and(shopCutoffAt($paid))->toBe('2026-12-09 03:00:00.000000')
        ->and(shopCutoffAt($pending))->toBe('2026-12-10 03:00:00.000000')
        ->and(shopCutoffAt($past))->toBe('2026-12-06 03:00:00.000000')
        ->and(shopCutoffAt($closed))->toBe('2026-12-14 03:00:00.000000')
        ->and(shopCutoffAt($otherDay))->toBe('2026-12-08 03:00:00.000000');

    // JSON の列はキーを並べ替えるので、順を見ない
    expect(AuditLog::query()->get()->map(fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->actor_id, $log->target_type, $log->target_id, $log->metadata])->all())
        ->toEqual([
            ['kitchen.cutoff_changed', ActorType::KitchenOwner, $this->owner->id, 'kitchen', (string) $this->kitchen->id, ['detail' => [
                'before' => ['daysBefore' => 1, 'minute' => 720],
                'after' => ['daysBefore' => 0, 'minute' => 540],
                'updatedDays' => 2,
            ]]],
        ]);

    // 戻った画面は、知らせを出し、締切のカードに新しい決まりを出す
    $dom = HTMLDocument::createFromString((string) $this->actingAs($this->owner->refresh(), 'kitchen')->get('/kitchen/shop')->getContent(), LIBXML_NOERROR);
    $card = $dom->getElementById('shop-cutoff')?->closest('section');
    expect(trim((string) $dom->querySelector('.toast > .grow')?->textContent))->toBe('保存しました')
        ->and($card?->querySelector('.k-cutoff__value')?->textContent)->toBe('当日 9:00');
});

it('前と同じ決まりの保存は、行も監査も書かない', function (): void {
    $day = shopCutoffDay($this->kitchen, '2026-12-09', '2026-12-08 04:00:00.000000');

    $this->put('/kitchen/shop/cutoff', ['cutoff_days_before' => '1', 'cutoff_minute' => '720'])
        ->assertRedirect(route('kitchen.shop'));

    expect(shopCutoffAt($day))->toBe('2026-12-08 04:00:00.000000')
        ->and(AuditLog::query()->count())->toBe(0);
});

it('選べる値でなければ締切を編集する画面へ戻して誤りを出し、何も書かない', function (array $input, string $message): void {
    $this->from('/kitchen/shop/cutoff')->followingRedirects()->put('/kitchen/shop/cutoff', $input)
        ->assertOk()
        ->assertSee('<p class="error" id="f-cutoff-err">＊'.$message.'</p>', false);

    expect(shopCutoffRule($this->kitchen))->toBe(['cutoff_days_before' => 1, 'cutoff_minute' => 720])
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '3 日前' => [['cutoff_days_before' => '3', 'cutoff_minute' => '720'], '締切の日を選び直してください'],
    '30 の倍数でない' => [['cutoff_days_before' => '1', 'cutoff_minute' => '725'], '締切の時刻を選び直してください'],
]);
