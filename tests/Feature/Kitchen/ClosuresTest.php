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
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 休業日（設計書 §6-2 K-9・Q-04・§13-2）を、オーナーの組の HTTP で確かめる。
| 店 A のオーナーでログインする。店 B の休業日は出ず、変わらないことも見る。
| 今日は JST の 2026-11-10（UTC では 11-09 の 15:30）。11 月の祝日は 11-03（過ぎた）と 11-23。
| テストの中は店の文脈が無いので、休業日は scope を外して引く。
*/

/**
 * その店の休業日（'Y-m-d' の一覧・日付の順）。
 *
 * @return list<string>
 */
function closuresTestDates(Kitchen $kitchen): array
{
    return KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)
        ->where('kitchen_id', $kitchen->id)->orderBy('date')->get()
        ->map(fn (KitchenClosure $row): string => JstDate::dateOf($row->date))
        ->values()->all();
}

function closuresTestClose(Kitchen $kitchen, string $date): KitchenClosure
{
    return KitchenClosure::factory()->create(['kitchen_id' => $kitchen->id, 'date' => $date]);
}

function closuresTestDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

/** 月表の、祝日をまとめて入れた知らせの字（口の下か見出しの下・無ければ null） */
function closuresTestHolidaysNotice(HTMLDocument $dom): ?string
{
    $notice = $dom->querySelector('form[action="'.route('kitchen.closures.holidays').'"] + .notice')
        ?? $dom->querySelector('.notice[data-notice="closure-holidays"]');

    return $notice === null ? null : trim((string) $notice->textContent);
}

/**
 * 監査の行の [操作, 人の種類, 人の id, 対象の種類, 対象の id, metadata] の一覧（id の順）。
 *
 * @return list<array{0: string, 1: ActorType, 2: int|null, 3: string|null, 4: string|null, 5: array<string, mixed>|null}>
 */
function closuresTestAudits(): array
{
    return AuditLog::query()->orderBy('id')->get()
        ->map(fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->actor_id, $log->target_type, $log->target_id, $log->metadata])
        ->all();
}

/** 祝日の表に無い最初の年 */
function closuresTestUncoveredYear(): int
{
    return (int) substr(JpHolidays::coveredUntil(), 0, 4) + 1;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 15:30:00', 'UTC'));
    // 月〜金だけ営業する
    $this->kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');
});

describe('月表', function (): void {
    it('既定は今月（JST）で、日ごとに休業日・祝日の名前・営業しない曜日の印を出す', function (): void {
        closuresTestClose($this->kitchen, '2026-11-20');
        closuresTestClose($this->kitchen, '2026-11-05');

        $response = $this->get('/kitchen/closures')->assertStatus(200);
        $dom = closuresTestDom((string) $response->getContent());

        $response->assertSee('2026年11月')
            ->assertSee('おんたけ弁当')
            ->assertSee('文化の日')
            ->assertSee('勤労感謝の日');

        expect($dom->querySelectorAll('.list > li'))->toHaveCount(30);

        $day = fn (string $date) => $dom->querySelector('li[data-date="'.$date.'"]');
        $toggle = fn (string $date) => $dom->querySelector('li[data-date="'.$date.'"] input[type="checkbox"][name="closed"]');

        // 休業日は切り替えが入り、そうでない日は外れている
        expect($toggle('2026-11-20')?->hasAttribute('checked'))->toBeTrue()
            ->and($toggle('2026-11-19')?->hasAttribute('checked'))->toBeFalse()
            // 今日は変えられる
            ->and($toggle('2026-11-10'))->not->toBeNull()
            // 過ぎた日は切り替えを出さず、休業日だったかだけを出す
            ->and($toggle('2026-11-09'))->toBeNull()
            ->and($toggle('2026-11-05'))->toBeNull()
            ->and(trim((string) $day('2026-11-05')?->textContent))->toContain('休業日')
            ->and(trim((string) $day('2026-11-04')?->textContent))->not->toContain('休業日')
            // 祝日の名前
            ->and((string) $day('2026-11-23')?->textContent)->toContain('勤労感謝の日')
            // 土日は営業しない曜日（11-14 は土・11-16 は月）
            ->and((string) $day('2026-11-14')?->textContent)->toContain('11月14日（土）')
            ->and((string) $day('2026-11-14')?->textContent)->toContain('営業しない曜日')
            ->and((string) $day('2026-11-16')?->textContent)->not->toContain('営業しない曜日');

        // 切り替えの送り先と日付
        expect($dom->querySelector('li[data-date="2026-11-20"] form[action="'.route('kitchen.closures.toggle').'"] input[name="date"][value="2026-11-20"]'))->not->toBeNull();
    });

    it('今月は前の月へのリンクを出さず、次の月へのリンクを出す', function (): void {
        $dom = closuresTestDom((string) $this->get('/kitchen/closures')->assertStatus(200)->getContent());

        expect($dom->querySelector('a[href="'.route('kitchen.closures', ['month' => '2026-10']).'"]'))->toBeNull()
            ->and($dom->querySelector('a[href="'.route('kitchen.closures', ['month' => '2026-12']).'"]'))->not->toBeNull();
    });

    it('12 か月先の月まで開け、その月は次の月へのリンクを出さない', function (): void {
        $response = $this->get('/kitchen/closures?month=2027-11')->assertStatus(200);
        $dom = closuresTestDom((string) $response->getContent());

        $response->assertSee('2027年11月');
        expect($dom->querySelectorAll('.list > li'))->toHaveCount(30)
            ->and($dom->querySelector('a[href="'.route('kitchen.closures', ['month' => '2027-10']).'"]'))->not->toBeNull()
            ->and($dom->querySelector('a[href="'.route('kitchen.closures', ['month' => '2027-12']).'"]'))->toBeNull();
    });

    it('月の形が違うか、開けない月なら、今月の月表へ戻す', function (string $query): void {
        $this->get('/kitchen/closures?'.$query)->assertRedirect(route('kitchen.closures'));
    })->with([
        '13 月' => ['month=2026-13'],
        '0 月' => ['month=2026-00'],
        '日まで付く' => ['month=2026-12-01'],
        '字' => ['month=abc'],
        '配列' => ['month[]=2026-12'],
        '前の月' => ['month=2026-10'],
        '13 か月先' => ['month=2027-12'],
    ]);

    it('この先の祝日のうち、まだ休業日でない日がある月にだけ、まとめて休業日にする口を出す', function (string $month, array $closed, bool $shown): void {
        foreach ($closed as $date) {
            closuresTestClose($this->kitchen, $date);
        }

        $dom = closuresTestDom((string) $this->get('/kitchen/closures?month='.$month)->assertStatus(200)->getContent());

        expect($dom->querySelector('form[action="'.route('kitchen.closures.holidays').'"] input[name="month"][value="'.$month.'"]') !== null)->toBe($shown);
    })->with([
        '11-23 が残る今月' => ['2026-11', [], true],
        '11-23 がもう休業日の今月' => ['2026-11', ['2026-11-23'], false],
        '祝日の無い 12 月' => ['2026-12', [], false],
        '祝日の多い 5 月' => ['2027-05', [], true],
        '5 月の祝日の 1 日だけが休業日' => ['2027-05', ['2027-05-04'], true],
        '5 月の祝日が全部休業日' => ['2027-05', ['2027-05-03', '2027-05-04', '2027-05-05'], false],
    ]);

    it('祝日の表に無い年の月も開け、祝日がまだ入っていないことを出し、まとめて入れる口は出さない', function (): void {
        $year = closuresTestUncoveredYear();
        $this->travelTo(CarbonImmutable::parse(($year - 1).'-06-10 03:00:00', 'UTC'));

        $response = $this->get('/kitchen/closures?month='.$year.'-01')->assertStatus(200);
        $dom = closuresTestDom((string) $response->getContent());

        expect($dom->querySelectorAll('.list > li'))->toHaveCount(31)
            ->and($dom->querySelector('form[action="'.route('kitchen.closures.holidays').'"]'))->toBeNull()
            ->and(trim((string) $dom->querySelector('details.tip .tip-box')?->textContent))->toBe('この年の祝日はまだ入っていません');

        // 表にある年の、祝日の無い月には出さない
        $this->get('/kitchen/closures?month='.($year - 1).'-06')->assertStatus(200)
            ->assertDontSee('この年の祝日はまだ入っていません');
    });

    it('ほかの店の休業日は出ない', function (): void {
        closuresTestClose($this->otherKitchen, '2026-11-20');

        $dom = closuresTestDom((string) $this->get('/kitchen/closures')->assertStatus(200)->getContent());

        expect($dom->querySelector('li[data-date="2026-11-20"] input[type="checkbox"][name="closed"]')?->hasAttribute('checked'))->toBeFalse();
    });

    it('ログインしていなければ、ログインへ戻す', function (): void {
        auth('kitchen')->logout();

        $this->get('/kitchen/closures')->assertRedirect('/kitchen/login');
    });
});

describe('1 日を立てる・外す', function (): void {
    it('休業日にして監査を 1 行書き、その月の月表へ知らせと取り消すを付けて戻す', function (): void {
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1'])
            ->assertRedirect(route('kitchen.closures', ['month' => '2026-12']))
            ->assertSessionHas('notice', [
                'for' => 'closure-2026-12-04',
                'text' => '12月4日を休業日にしました',
                'undo' => route('kitchen.closures.toggle', ['date' => '2026-12-04', 'closed' => 0]),
                'tone' => 'quiet',
            ]);

        $row = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole();
        expect($row->kitchen_id)->toBe($this->kitchen->id)
            ->and(JstDate::dateOf($row->date))->toBe('2026-12-04');

        expect(closuresTestAudits())->toEqual([
            ['kitchen.day_closed', ActorType::KitchenOwner, $this->owner->id, 'kitchen_closure', (string) $row->id, ['detail' => ['date' => '2026-12-04', 'open' => false]]],
        ]);
        expect($row->is_open)->toBeFalse();
    });

    it('範囲の端の日も休業日にできる', function (string $date, string $month): void {
        $this->post('/kitchen/closures/toggle', ['date' => $date, 'closed' => '1'])
            ->assertRedirect(route('kitchen.closures', ['month' => $month]));

        expect(closuresTestDates($this->kitchen))->toBe([$date]);
    })->with([
        '今日' => ['2026-11-10', '2026-11'],
        '12 か月先の月の終わり' => ['2027-11-30', '2027-11'],
    ]);

    it('同じ日を 2 回立てても 1 行で、監査も増えず、取り消すを出さない', function (): void {
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1']);
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1'])
            ->assertRedirect(route('kitchen.closures', ['month' => '2026-12']))
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === null);

        expect(closuresTestDates($this->kitchen))->toBe(['2026-12-04'])
            ->and(closuresTestAudits())->toHaveCount(1);
    });

    it('休業日を外して監査を 1 行書き、押し直しでは何も書かない', function (): void {
        $row = closuresTestClose($this->kitchen, '2026-12-04');

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '0'])
            ->assertRedirect(route('kitchen.closures', ['month' => '2026-12']))
            ->assertSessionHas('notice', [
                'for' => 'closure-2026-12-04',
                'text' => '12月4日を営業日に戻しました',
                'undo' => route('kitchen.closures.toggle', ['date' => '2026-12-04', 'closed' => 1]),
                'tone' => 'ok',
            ]);

        expect(closuresTestDates($this->kitchen))->toBe([])
            ->and(closuresTestAudits())->toEqual([
                ['kitchen.day_exception_removed', ActorType::KitchenOwner, $this->owner->id, 'kitchen_closure', (string) $row->id, ['detail' => ['date' => '2026-12-04', 'open' => true]]],
            ]);

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '0'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === null);

        expect(closuresTestAudits())->toHaveCount(1);
    });

    it('取り消すの URL で前の形に戻せる', function (): void {
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1']);

        $this->post(route('kitchen.closures.toggle', ['date' => '2026-12-04', 'closed' => 0]))
            ->assertRedirect(route('kitchen.closures', ['month' => '2026-12']));

        expect(closuresTestDates($this->kitchen))->toBe([])
            ->and(array_column(closuresTestAudits(), 0))->toBe(['kitchen.day_closed', 'kitchen.day_exception_removed']);
    });

    it('過ぎた日・開けない月の日・形の違う入力は 422 で断り、行も監査も書かない', function (array $input): void {
        closuresTestClose($this->kitchen, '2026-11-05');

        $this->post('/kitchen/closures/toggle', $input)->assertStatus(422);

        expect(closuresTestDates($this->kitchen))->toBe(['2026-11-05'])
            ->and(closuresTestAudits())->toBe([]);
    })->with([
        '昨日（JST）を立てる' => [['date' => '2026-11-09', 'closed' => '1']],
        '過ぎた休業日を外す' => [['date' => '2026-11-05', 'closed' => '0']],
        '13 か月先の月の日' => [['date' => '2027-12-01', 'closed' => '1']],
        '無い日' => [['date' => '2026-11-31', 'closed' => '1']],
        '日付の形が違う' => [['date' => '2026/12/04', 'closed' => '1']],
        '日付が無い' => [['closed' => '1']],
        '立てるか外すかが無い' => [['date' => '2026-12-04']],
        '立てるか外すかが 2' => [['date' => '2026-12-04', 'closed' => '2']],
    ]);

    it('ほかの店の同じ日の行は変わらない', function (): void {
        closuresTestClose($this->otherKitchen, '2026-12-04');
        closuresTestClose($this->otherKitchen, '2026-12-03');
        KitchenClosure::factory()->open()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-12-05']);

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-04', 'closed' => '1']);
        // 12-03（木）は営業のまま、12-05（土）は休みのまま。ほかの店の行を見て変えたことにしない
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-03', 'closed' => '0'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === null);
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-05', 'closed' => '1'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === null);

        expect(closuresTestDates($this->kitchen))->toBe(['2026-12-04'])
            ->and(closuresTestDates($this->otherKitchen))->toBe(['2026-12-03', '2026-12-04', '2026-12-05'])
            ->and(KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $this->otherKitchen->id)->where('is_open', true)->count())->toBe(1)
            ->and(array_column(closuresTestAudits(), 0))->toBe(['kitchen.day_closed']);
    });
});

describe('臨時営業と毎週の決まり（D-63）', function (): void {
    it('毎週は休みの土曜を営業にすると、営業の行を入れて監査を 1 行書き、休みに戻すと行を消す', function (): void {
        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-05', 'closed' => '0'])
            ->assertRedirect(route('kitchen.closures', ['month' => '2026-12']))
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === route('kitchen.closures.toggle', ['date' => '2026-12-05', 'closed' => 1]));

        $row = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole();
        expect($row->kitchen_id)->toBe($this->kitchen->id)
            ->and(JstDate::dateOf($row->date))->toBe('2026-12-05')
            ->and($row->is_open)->toBeTrue();

        $this->post('/kitchen/closures/toggle', ['date' => '2026-12-05', 'closed' => '1'])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === route('kitchen.closures.toggle', ['date' => '2026-12-05', 'closed' => 0]));

        expect(closuresTestDates($this->kitchen))->toBe([])
            ->and(closuresTestAudits())->toEqual([
                ['kitchen.day_opened', ActorType::KitchenOwner, $this->owner->id, 'kitchen_closure', (string) $row->id, ['detail' => ['date' => '2026-12-05', 'open' => true]]],
                ['kitchen.day_exception_removed', ActorType::KitchenOwner, $this->owner->id, 'kitchen_closure', (string) $row->id, ['detail' => ['date' => '2026-12-05', 'open' => false]]],
            ]);
    });

    it('毎週の決まりのままの日を同じ向きに押しても、行も監査も書かず、取り消すを出さない', function (string $date, string $closed): void {
        $this->post('/kitchen/closures/toggle', ['date' => $date, 'closed' => $closed])
            ->assertSessionHas('notice', fn (array $notice): bool => $notice['undo'] === null);

        expect(closuresTestDates($this->kitchen))->toBe([])
            ->and(closuresTestAudits())->toBe([]);
    })->with([
        '休みの土曜を休みに' => ['2026-12-05', '1'],
        '営業の金曜を営業に' => ['2026-12-04', '0'],
    ]);

    it('毎週の決まりを変えて決まりと同じになった行は、逆の向きに押すと 1 行のまま書き換える', function (string $date, string $closed, bool $before, bool $after, string $action): void {
        $row = KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => $date, 'is_open' => $before]);

        $this->post('/kitchen/closures/toggle', ['date' => $date, 'closed' => $closed]);

        $rows = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->get();
        expect($rows)->toHaveCount(1)
            ->and($rows[0]->id)->toBe($row->id)
            ->and($rows[0]->is_open)->toBe($after)
            ->and(array_column(closuresTestAudits(), 0))->toBe([$action]);
    })->with([
        // 12-04 は金曜（営業）。前は休みの曜日だったときの「営業」の行が残っている
        '営業の金曜に残った営業の行を休みに' => ['2026-12-04', '1', true, false, 'kitchen.day_closed'],
        // 12-05 は土曜（休み）。前は営業の曜日だったときの「休み」の行が残っている
        '休みの土曜に残った休みの行を営業に' => ['2026-12-05', '0', false, true, 'kitchen.day_opened'],
    ]);

    it('月表は、毎週の休みの曜日を休みとして、臨時営業の日を営業として出す', function (): void {
        KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-11-14']);

        $dom = closuresTestDom((string) $this->get('/kitchen/closures')->assertStatus(200)->getContent());
        $toggle = fn (string $date) => $dom->querySelector('li[data-date="'.$date.'"] input[type="checkbox"][name="closed"]');

        // 11-14 は土曜（臨時営業）、11-15 は日曜（休み）
        expect($toggle('2026-11-14')?->hasAttribute('checked'))->toBeFalse()
            ->and($toggle('2026-11-15')?->hasAttribute('checked'))->toBeTrue()
            ->and((string) $dom->querySelector('li[data-date="2026-11-14"]')?->textContent)->toContain('営業しない曜日');
    });
});

describe('祝日をまとめて休業日にする', function (): void {
    it('この先の祝日だけを休業日にし、月と件数の監査を 1 行書く', function (): void {
        $this->post('/kitchen/closures/holidays', ['month' => '2026-11'])
            ->assertRedirect(route('kitchen.closures', ['month' => '2026-11']))
            ->assertSessionHas('notice', [
                'for' => 'closure-holidays',
                'text' => '祝日を 1 日、休業日にしました',
                'undo' => null,
                'tone' => 'ok',
            ]);

        // 11-03 は過ぎているので入れない
        expect(closuresTestDates($this->kitchen))->toBe(['2026-11-23']);

        // 入れ終えて口が無くなっても、知らせは見出しの下に出る
        $dom = closuresTestDom((string) $this->get('/kitchen/closures?month=2026-11')->assertStatus(200)->getContent());
        expect($dom->querySelector('form[action="'.route('kitchen.closures.holidays').'"]'))->toBeNull()
            ->and(closuresTestHolidaysNotice($dom))->toBe('祝日を 1 日、休業日にしました')
            ->and($dom->querySelector('.notice[data-notice="closure-holidays"] svg.ok'))->not->toBeNull();

        // JSON の列はキーを並べ替えるので、順を見ない
        expect(closuresTestAudits())->toEqual([
            ['kitchen.closure_holidays_added', ActorType::KitchenOwner, $this->owner->id, 'kitchen', (string) $this->kitchen->id, ['detail' => ['month' => '2026-11', 'count' => 1]]],
        ]);
    });

    it('もう休業日の祝日は数えず、押し直しても行も監査も増えない', function (): void {
        closuresTestClose($this->kitchen, '2027-05-04');

        $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
            ->assertSessionHas('notice.text', '祝日を 2 日、休業日にしました');

        expect(closuresTestDates($this->kitchen))->toBe(['2027-05-03', '2027-05-04', '2027-05-05'])
            // JSON の列はキーを並べ替えるので、順を見ない
            ->and(closuresTestAudits())->toEqual([
                ['kitchen.closure_holidays_added', ActorType::KitchenOwner, $this->owner->id, 'kitchen', (string) $this->kitchen->id, ['detail' => ['month' => '2027-05', 'count' => 2]]],
            ]);

        $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
            ->assertRedirect(route('kitchen.closures', ['month' => '2027-05']))
            ->assertSessionHas('notice', [
                'for' => 'closure-holidays',
                'text' => 'この月の祝日は、もう休業日です',
                'undo' => null,
                'tone' => 'quiet',
            ]);

        expect(closuresTestDates($this->kitchen))->toHaveCount(3)
            ->and(closuresTestAudits())->toHaveCount(1);

        $dom = closuresTestDom((string) $this->get('/kitchen/closures?month=2027-05')->assertStatus(200)->getContent());
        expect(closuresTestHolidaysNotice($dom))->toBe('この月の祝日は、もう休業日です');
    });

    it('この先の祝日が無い月は何も書かず、その旨を見出しの下に出す', function (string $now, string $month): void {
        $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

        $this->post('/kitchen/closures/holidays', ['month' => $month])
            ->assertRedirect(route('kitchen.closures', ['month' => $month]))
            ->assertSessionHas('notice', [
                'for' => 'closure-holidays',
                'text' => 'この月に、これからの祝日はありません',
                'undo' => null,
                'tone' => 'quiet',
            ]);

        expect(closuresTestDates($this->kitchen))->toBe([])
            ->and(closuresTestAudits())->toBe([]);

        $dom = closuresTestDom((string) $this->get('/kitchen/closures?month='.$month)->assertStatus(200)->getContent());
        expect($dom->querySelector('form[action="'.route('kitchen.closures.holidays').'"]'))->toBeNull()
            ->and(closuresTestHolidaysNotice($dom))->toBe('この月に、これからの祝日はありません');
    })->with([
        '祝日の無い 12 月' => ['2026-11-09 15:30:00', '2026-12'],
        // JST の 11-24。11 月の祝日（11-03・11-23）は全部過ぎた（古いタブから押した）
        '祝日が全部過ぎた今月' => ['2026-11-23 15:30:00', '2026-11'],
    ]);

    it('まとめて入れた知らせは、口がある月では口の下にだけ出す', function (): void {
        // 押した後に、ほかのタブで 1 日外した（口が出る月に戻った）
        closuresTestClose($this->kitchen, '2027-05-04');
        closuresTestClose($this->kitchen, '2027-05-05');
        $this->withSession(['notice' => ['for' => 'closure-holidays', 'text' => '祝日を 2 日、休業日にしました', 'undo' => null, 'tone' => 'ok']]);

        $dom = closuresTestDom((string) $this->get('/kitchen/closures?month=2027-05')->assertStatus(200)->getContent());

        expect($dom->querySelector('form[action="'.route('kitchen.closures.holidays').'"]'))->not->toBeNull()
            ->and(closuresTestHolidaysNotice($dom))->toBe('祝日を 2 日、休業日にしました')
            ->and($dom->querySelector('.notice[data-notice="closure-holidays"]'))->toBeNull()
            ->and($dom->querySelectorAll('.notice'))->toHaveCount(1);
    });

    it('ほかの店の行は変わらず、ほかの店の休業日は数えない', function (): void {
        closuresTestClose($this->otherKitchen, '2027-05-03');

        $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
            ->assertSessionHas('notice.text', '祝日を 3 日、休業日にしました');

        expect(closuresTestDates($this->kitchen))->toBe(['2027-05-03', '2027-05-04', '2027-05-05'])
            ->and(closuresTestDates($this->otherKitchen))->toBe(['2027-05-03']);
    });

    it('毎週は休みの曜日の祝日には行を入れず、臨時営業の祝日は上書きせず、決まりと同じ営業の行は休みに書き換える', function (): void {
        // 月曜を休みにする（火〜金）。2027-05-03 は月曜・05-04 は火曜・05-05 は水曜
        StateWrites::run(fn () => $this->kitchen->forceFill(['business_weekdays' => BusinessWeekdays::fromIsoDays([2, 3, 4, 5])->toBits()])->save());
        $opened = KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2027-05-03']);
        // 前に水曜が休みだったときの「営業」の行が残っている
        $stale = KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2027-05-05']);

        $this->post('/kitchen/closures/holidays', ['month' => '2027-05'])
            ->assertSessionHas('notice.text', '祝日を 2 日、休業日にしました');

        $rows = KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->where('kitchen_id', $this->kitchen->id)->orderBy('date')->get();
        expect($rows->map(fn (KitchenClosure $row): array => [JstDate::dateOf($row->date), $row->is_open])->all())
            ->toBe([['2027-05-03', true], ['2027-05-04', false], ['2027-05-05', false]])
            ->and($rows[0]->id)->toBe($opened->id)
            ->and($rows[2]->id)->toBe($stale->id);

        // 残りの祝日（05-03）は臨時営業なので、口は出さない
        $dom = closuresTestDom((string) $this->get('/kitchen/closures?month=2027-05')->assertStatus(200)->getContent());
        expect($dom->querySelector('form[action="'.route('kitchen.closures.holidays').'"]'))->toBeNull();
    });

    it('月の形が違うか、開けない月なら 422 で断り、行も監査も書かない', function (array $input): void {
        $this->travelTo(CarbonImmutable::parse('2027-06-10 03:00:00', 'UTC'));

        $this->post('/kitchen/closures/holidays', $input)->assertStatus(422);

        expect(closuresTestDates($this->kitchen))->toBe([])
            ->and(closuresTestAudits())->toBe([]);
    })->with([
        '月が無い' => [[]],
        '13 月' => [['month' => '2027-13']],
        '字' => [['month' => 'abc']],
        '配列' => [['month' => ['2027-07']]],
        '前の月' => [['month' => '2027-05']],
        '13 か月先' => [['month' => '2028-07']],
    ]);

    it('祝日の表に無い年の月は 422 で断り、行も監査も書かない', function (): void {
        $year = closuresTestUncoveredYear();
        $this->travelTo(CarbonImmutable::parse(($year - 1).'-06-10 03:00:00', 'UTC'));

        $this->post('/kitchen/closures/holidays', ['month' => $year.'-01'])->assertStatus(422);

        expect(closuresTestDates($this->kitchen))->toBe([])
            ->and(closuresTestAudits())->toBe([]);
    });
});
