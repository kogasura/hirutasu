<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Calendar\JpHolidays;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Domain\Time\JstDate;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\Scopes\KitchenScope;
use App\Support\StateWrites;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 祝日をまとめて休みにする口（設計書 §6-2 K-9・D-63）を、オーナーの組の HTTP で確かめる。口はお店の画面のカレンダーの下にある。
| 店 A（月〜金だけ営業）のオーナーでログインする。店 B の行は変わらないことも見る。
| 今日は JST の 2026-11-10（UTC では 11-09 の 15:30）。11 月の祝日は 11-03（過ぎた）と 11-23。2027-05 の祝日は 05-03・05-04・05-05。
| 注文のある日を飛ばすことは ClosuresWithOrdersTest で見る。
*/

/**
 * その店の休業日の行（'Y-m-d' の一覧・日付の順）。
 *
 * @return list<string>
 */
function shopHolidaysDates(Kitchen $kitchen): array
{
    return KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)
        ->where('kitchen_id', $kitchen->id)->orderBy('date')->get()
        ->map(fn (KitchenClosure $row): string => JstDate::dateOf($row->date))
        ->values()->all();
}

function shopHolidaysClose(Kitchen $kitchen, string $date): KitchenClosure
{
    return KitchenClosure::factory()->create(['kitchen_id' => $kitchen->id, 'date' => $date]);
}

function shopHolidaysDom(string $month): HTMLDocument
{
    return HTMLDocument::createFromString((string) test()->get('/kitchen/shop?month='.$month)->assertStatus(200)->getContent(), LIBXML_NOERROR);
}

/** まとめて休みにする口の form（無ければ null） */
function shopHolidaysForm(HTMLDocument $dom): ?Element
{
    return $dom->querySelector('form[action="'.route('kitchen.shop.holidays').'"]');
}

/** 祝日をまとめて休みにした知らせの字（口の下か、口が無い月はカレンダーの下・無ければ null） */
function shopHolidaysNotice(HTMLDocument $dom): ?string
{
    $notice = $dom->querySelector('form[action="'.route('kitchen.shop.holidays').'"] + .notice')
        ?? $dom->querySelector('.k-cal > .notice');

    return $notice === null ? null : trim((string) $notice->textContent);
}

/**
 * 監査の行の [操作, 人の種類, 人の id, 対象の種類, 対象の id, metadata] の一覧（id の順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: int|null, 3: string|null, 4: string|null, 5: array<string, mixed>|null}>
 */
function shopHolidaysAudits(): array
{
    return AuditLog::query()->orderBy('id')->get()
        ->map(fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->actor_id, $log->target_type, $log->target_id, $log->metadata])
        ->all();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 15:30:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create(['business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits()]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');
});

it('この先の祝日のうち、毎週は営業でまだ休みでない日がある月にだけ、口を出す', function (string $month, array $closed, bool $shown): void {
    foreach ($closed as $date) {
        shopHolidaysClose($this->kitchen, $date);
    }

    $form = shopHolidaysForm(shopHolidaysDom($month));

    expect($form?->querySelector('input[name="month"][value="'.$month.'"]') !== null)->toBe($shown);
    if ($shown) {
        expect((string) $form?->querySelector('button[type="submit"] [x-text="submitText"]')?->textContent)->toBe('この月の祝日を休業日にする');
    }
})->with([
    '11-23 が残る今月' => ['2026-11', [], true],
    '11-23 がもう休みの今月' => ['2026-11', ['2026-11-23'], false],
    '祝日の無い 12 月' => ['2026-12', [], false],
    '祝日の多い 5 月' => ['2027-05', [], true],
    '5 月の祝日の 1 日だけが休み' => ['2027-05', ['2027-05-04'], true],
    '5 月の祝日が全部休み' => ['2027-05', ['2027-05-03', '2027-05-04', '2027-05-05'], false],
]);

it('祝日の表に無い年の月には口を出さない', function (): void {
    $year = (int) substr(JpHolidays::coveredUntil(), 0, 4) + 1;
    $this->travelTo(CarbonImmutable::parse(($year - 1).'-06-10 03:00:00', 'UTC'));

    expect(shopHolidaysForm(shopHolidaysDom($year.'-01')))->toBeNull();
});

it('この先の祝日だけを休みにし、月と件数の監査を 1 行書き、入れ終えた月は知らせをカレンダーの下に出す', function (): void {
    $this->post('/kitchen/shop/holidays', ['month' => '2026-11'])
        ->assertRedirect(route('kitchen.shop', ['month' => '2026-11']))
        ->assertSessionHas('notice', [
            'for' => 'holidays',
            'text' => '祝日を 1 日、休業日にしました',
            'undo' => null,
            'tone' => 'ok',
        ]);

    // 11-03 は過ぎているので入れない
    expect(shopHolidaysDates($this->kitchen))->toBe(['2026-11-23']);

    $dom = shopHolidaysDom('2026-11');
    expect(shopHolidaysForm($dom))->toBeNull()
        ->and(shopHolidaysNotice($dom))->toBe('祝日を 1 日、休業日にしました')
        ->and($dom->querySelector('.k-cal > .notice svg.ok'))->not->toBeNull()
        // 祝日の日はカレンダーで休みになり、例外の印が付く
        ->and($dom->querySelector('a[data-date="2026-11-23"] .k-cal__mark'))->not->toBeNull();

    // JSON の列はキーを並べ替えるので、順を見ない
    expect(shopHolidaysAudits())->toEqual([
        ['kitchen.closure_holidays_added', ActorType::KitchenOwner, $this->owner->id, 'kitchen', (string) $this->kitchen->id, ['detail' => ['month' => '2026-11', 'count' => 1]]],
    ]);
});

it('もう休みの祝日は数えず、押し直しても行も監査も増えない', function (): void {
    shopHolidaysClose($this->kitchen, '2027-05-04');

    $this->post('/kitchen/shop/holidays', ['month' => '2027-05'])
        ->assertSessionHas('notice.text', '祝日を 2 日、休業日にしました');

    $this->post('/kitchen/shop/holidays', ['month' => '2027-05'])
        ->assertRedirect(route('kitchen.shop', ['month' => '2027-05']))
        ->assertSessionHas('notice', [
            'for' => 'holidays',
            'text' => 'この月の祝日は、もう休業日です',
            'undo' => null,
            'tone' => 'quiet',
        ]);

    expect(shopHolidaysDates($this->kitchen))->toBe(['2027-05-03', '2027-05-04', '2027-05-05'])
        ->and(shopHolidaysAudits())->toHaveCount(1)
        ->and(shopHolidaysNotice(shopHolidaysDom('2027-05')))->toBe('この月の祝日は、もう休業日です');
});

it('この先の祝日が無い月は何も書かず、その旨をカレンダーの下に出す', function (string $now, string $month): void {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

    $this->post('/kitchen/shop/holidays', ['month' => $month])
        ->assertRedirect(route('kitchen.shop', ['month' => $month]))
        ->assertSessionHas('notice', [
            'for' => 'holidays',
            'text' => 'この月に、これからの祝日はありません',
            'undo' => null,
            'tone' => 'quiet',
        ]);

    expect(shopHolidaysDates($this->kitchen))->toBe([])
        ->and(shopHolidaysAudits())->toBe([])
        ->and(shopHolidaysNotice(shopHolidaysDom($month)))->toBe('この月に、これからの祝日はありません');
})->with([
    '祝日の無い 12 月' => ['2026-11-09 15:30:00', '2026-12'],
    // JST の 11-24。11 月の祝日（11-03・11-23）は全部過ぎた（古いタブから押した）
    '祝日が全部過ぎた今月' => ['2026-11-23 15:30:00', '2026-11'],
]);

it('まとめて入れた知らせは、口がある月では口の下にだけ出す', function (): void {
    // 押した後に、ほかのタブで 1 日外した（口が出る月に戻った）
    shopHolidaysClose($this->kitchen, '2027-05-04');
    shopHolidaysClose($this->kitchen, '2027-05-05');
    $this->withSession(['notice' => ['for' => 'holidays', 'text' => '祝日を 2 日、休業日にしました', 'undo' => null, 'tone' => 'ok']]);

    $dom = shopHolidaysDom('2027-05');

    expect(shopHolidaysForm($dom))->not->toBeNull()
        ->and(shopHolidaysNotice($dom))->toBe('祝日を 2 日、休業日にしました')
        ->and($dom->querySelectorAll('.notice'))->toHaveCount(1);
});

it('ほかの店の行は変わらず、ほかの店の休みは数えない', function (): void {
    shopHolidaysClose($this->otherKitchen, '2027-05-03');

    $this->post('/kitchen/shop/holidays', ['month' => '2027-05'])
        ->assertSessionHas('notice.text', '祝日を 3 日、休業日にしました');

    expect(shopHolidaysDates($this->kitchen))->toBe(['2027-05-03', '2027-05-04', '2027-05-05'])
        ->and(shopHolidaysDates($this->otherKitchen))->toBe(['2027-05-03']);
});

it('毎週は休みの曜日の祝日には行を入れず、臨時営業の祝日は上書きせず、決まりと同じ営業の行は休みに書き換える', function (): void {
    // 月曜を休みにする（火〜金）。2027-05-03 は月曜・05-04 は火曜・05-05 は水曜
    StateWrites::run(fn () => $this->kitchen->forceFill(['business_weekdays' => BusinessWeekdays::fromIsoDays([2, 3, 4, 5])->toBits()])->save());
    $opened = KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2027-05-03']);
    // 前に水曜が休みだったときの「営業」の行が残っている
    $stale = KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2027-05-05']);

    $this->post('/kitchen/shop/holidays', ['month' => '2027-05'])
        ->assertSessionHas('notice.text', '祝日を 2 日、休業日にしました');

    $rows = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $this->kitchen->id)->orderBy('date')->get();
    expect($rows->map(fn (KitchenClosure $row): array => [JstDate::dateOf($row->date), $row->is_open])->all())
        ->toBe([['2027-05-03', true], ['2027-05-04', false], ['2027-05-05', false]])
        ->and($rows[0]->id)->toBe($opened->id)
        ->and($rows[2]->id)->toBe($stale->id)
        // 残りの祝日（05-03）は臨時営業なので、口は出さない
        ->and(shopHolidaysForm(shopHolidaysDom('2027-05')))->toBeNull();
});

it('月の形が違うか、開けない月なら 422 で断り、行も監査も書かない', function (array $input): void {
    $this->travelTo(CarbonImmutable::parse('2027-06-10 03:00:00', 'UTC'));

    $this->post('/kitchen/shop/holidays', $input)->assertStatus(422);

    expect(shopHolidaysDates($this->kitchen))->toBe([])
        ->and(shopHolidaysAudits())->toBe([]);
})->with([
    '月が無い' => [[]],
    '13 月' => [['month' => '2027-13']],
    '字' => [['month' => 'abc']],
    '配列' => [['month' => ['2027-07']]],
    '前の月' => [['month' => '2027-05']],
    '13 か月先' => [['month' => '2028-07']],
]);

it('祝日の表に無い年の月は 422 で断り、行も監査も書かない', function (): void {
    $year = (int) substr(JpHolidays::coveredUntil(), 0, 4) + 1;
    $this->travelTo(CarbonImmutable::parse(($year - 1).'-06-10 03:00:00', 'UTC'));

    $this->post('/kitchen/shop/holidays', ['month' => $year.'-01'])->assertStatus(422);

    expect(shopHolidaysDates($this->kitchen))->toBe([])
        ->and(shopHolidaysAudits())->toBe([]);
});
