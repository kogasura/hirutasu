<?php

declare(strict_types=1);

use App\Domain\Calendar\JpHolidays;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| お店の画面の営業日のカレンダー（設計書 §6-2 K-9・§13-2・D-63）を、オーナーの組の HTTP で確かめる。
| 店 A（月〜金だけ営業）のオーナーでログインする。店 B の例外の行は出ないことも見る。
| 今日は JST の 2026-11-10（火・UTC では 11-09 の 15:30）。11 月の祝日は 11-03（過ぎた）と 11-23。2026-11-01 は日曜。
| 祝日をまとめて休みにする口は ShopHolidaysTest、日の画面は ShopDayTest で見る。
*/

function shopCalendarDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

function shopCalendarGet(string $query = ''): HTMLDocument
{
    return shopCalendarDom((string) test()->get('/kitchen/shop'.$query)->assertStatus(200)->getContent());
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 15:30:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');
});

describe('月の表', function (): void {
    it('既定は今月（JST）で、月〜日の 7 列に日を並べ、月の前の空きのマスを残す', function (): void {
        $dom = shopCalendarGet();

        expect(trim((string) $dom->querySelector('.k-cal .section-label')?->textContent))->toBe('営業日')
            ->and(trim((string) $dom->querySelector('.k-cal__month')?->textContent))->toBe('2026年11月')
            ->and(array_map(fn ($th): string => trim((string) $th->textContent), iterator_to_array($dom->querySelectorAll('.k-cal__table th'))))
            ->toBe(['月', '火', '水', '木', '金', '土', '日'])
            ->and($dom->querySelectorAll('.k-cal__day'))->toHaveCount(30);

        // 11-01 は日曜なので、1 行目は 6 つ空いて 7 つ目が 1 日
        $first = $dom->querySelectorAll('.k-cal__table tbody tr')[0];
        $cells = $first?->querySelectorAll('td');
        expect($cells)->toHaveCount(7)
            ->and(trim((string) $cells?->item(5)?->textContent))->toBe('')
            ->and($cells?->item(6)?->querySelector('.k-cal__day')?->getAttribute('data-date'))->toBe('2026-11-01');
        foreach ($dom->querySelectorAll('.k-cal__table tbody tr') as $row) {
            expect($row->querySelectorAll('td'))->toHaveCount(7);
        }
    });

    it('営業の日は緑、休みの日は「休」、例外の日は印と名前で出し、ほかの店の行は出さない', function (): void {
        // 11-20（金）は臨時休業、11-21（土）は臨時営業、11-19（木）は決まりと同じ営業の行（前の決まりの名残）
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-11-20']);
        KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-11-21']);
        KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-11-19']);
        KitchenClosure::factory()->create(['kitchen_id' => $this->otherKitchen->id, 'date' => '2026-11-18']);

        $dom = shopCalendarGet();
        $cell = fn (string $date) => $dom->querySelector('a.k-cal__day[data-date="'.$date.'"]');

        expect($cell('2026-11-18')?->getAttribute('class'))->toContain('is-open')
            ->and($cell('2026-11-18')?->getAttribute('aria-label'))->toBe('11月18日（水） 営業')
            ->and($cell('2026-11-18')?->querySelector('.k-cal__off'))->toBeNull()
            ->and($cell('2026-11-18')?->querySelector('.k-cal__mark'))->toBeNull()
            // 毎週の休み（日曜）
            ->and($cell('2026-11-22')?->getAttribute('class'))->toContain('is-closed')
            ->and(trim((string) $cell('2026-11-22')?->querySelector('.k-cal__off')?->textContent))->toBe('休')
            ->and($cell('2026-11-22')?->getAttribute('aria-label'))->toBe('11月22日（日） 休み')
            ->and($cell('2026-11-22')?->querySelector('.k-cal__mark'))->toBeNull()
            // 臨時休業
            ->and($cell('2026-11-20')?->getAttribute('class'))->toContain('is-closed')
            ->and($cell('2026-11-20')?->getAttribute('aria-label'))->toBe('11月20日（金） 休み 毎週の決まりと違う日')
            ->and($cell('2026-11-20')?->querySelector('.k-cal__mark'))->not->toBeNull()
            // 臨時営業
            ->and($cell('2026-11-21')?->getAttribute('class'))->toContain('is-open')
            ->and($cell('2026-11-21')?->getAttribute('aria-label'))->toBe('11月21日（土） 営業 毎週の決まりと違う日')
            ->and($cell('2026-11-21')?->querySelector('.k-cal__mark'))->not->toBeNull()
            // 決まりと同じ向きの行には印を付けない
            ->and($cell('2026-11-19')?->querySelector('.k-cal__mark'))->toBeNull();
    });

    it('今日は枠と aria-current で出し、今日から先の日は日の画面へのリンク、過ぎた日はリンクにしない', function (): void {
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-11-05']);

        $dom = shopCalendarGet();
        $today = $dom->querySelector('[data-date="2026-11-10"]');

        expect($today?->tagName)->toBe('A')
            ->and($today?->getAttribute('class'))->toContain('is-today')
            ->and($today?->getAttribute('aria-current'))->toBe('date')
            ->and($today?->getAttribute('href'))->toBe(route('kitchen.shop.day', ['date' => '2026-11-10']))
            ->and($dom->querySelectorAll('[aria-current="date"]'))->toHaveCount(1)
            ->and($dom->querySelectorAll('a.k-cal__day'))->toHaveCount(21)
            ->and($dom->querySelector('a.k-cal__day[data-date="2026-11-30"]')?->getAttribute('href'))->toBe(route('kitchen.shop.day', ['date' => '2026-11-30']));

        // 過ぎた日（11-09 は営業・11-05 は臨時休業）は押せない形で、休みかどうかは出す
        $yesterday = $dom->querySelector('[data-date="2026-11-09"]');
        $closed = $dom->querySelector('[data-date="2026-11-05"]');
        expect($yesterday?->tagName)->toBe('SPAN')
            ->and($yesterday?->getAttribute('class'))->toContain('is-past')
            ->and($yesterday?->querySelector('.k-cal__off'))->toBeNull()
            ->and($closed?->tagName)->toBe('SPAN')
            ->and(trim((string) $closed?->querySelector('.k-cal__off')?->textContent))->toBe('休')
            ->and($dom->querySelectorAll('span.k-cal__day.is-past'))->toHaveCount(9);
    });

    it('表の下にその月の祝日と、印のある月だけ印の説明を出し、毎週の休みへのリンクを出す', function (): void {
        // 過ぎた日の例外には印を出さないので、説明も出さない
        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-11-05']);
        $dom = shopCalendarGet();

        expect(array_map(fn ($li): string => trim((string) $li->textContent), iterator_to_array($dom->querySelectorAll('.k-cal__holidays li'))))
            ->toBe(['11/3 文化の日', '11/23 勤労感謝の日'])
            ->and($dom->querySelector('.k-cal__legend'))->toBeNull()
            ->and(trim((string) $dom->querySelector('.k-cal a[href="'.route('kitchen.shop.weekdays').'"]')?->textContent))->toBe('毎週の休み');

        KitchenClosure::factory()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-11-20']);
        expect(trim((string) shopCalendarGet()->querySelector('.k-cal__legend')?->textContent))->toBe('• 毎週の決まりと違う日');

        // 祝日の無い月は祝日の一覧を出さない
        expect(shopCalendarGet('?month=2026-12')->querySelector('.k-cal__holidays'))->toBeNull();
    });

    it('今月は前の月へのリンクを出さず、次の月へのリンクを出し、月の見出しを真ん中の列に置く', function (): void {
        $dom = shopCalendarGet();

        // 前の月の側は空きの span（見出しを真ん中に置くため）
        expect(array_map(fn ($child): string => $child->tagName, iterator_to_array($dom->querySelector('.k-cal__nav')?->children ?? [])))->toBe(['SPAN', 'H3', 'A'])
            ->and($dom->querySelector('a[href="'.route('kitchen.shop', ['month' => '2026-10']).'"]'))->toBeNull()
            ->and(trim((string) $dom->querySelector('a[href="'.route('kitchen.shop', ['month' => '2026-12']).'"]')?->textContent))->toBe('次の月 ›');
    });

    it('12 か月先の月まで開け、その月は次の月へのリンクを出さない', function (): void {
        $dom = shopCalendarGet('?month=2027-11');

        expect(trim((string) $dom->querySelector('.k-cal__month')?->textContent))->toBe('2027年11月')
            ->and($dom->querySelectorAll('a.k-cal__day'))->toHaveCount(30)
            ->and(trim((string) $dom->querySelector('a[href="'.route('kitchen.shop', ['month' => '2027-10']).'"]')?->textContent))->toBe('‹ 前の月')
            ->and($dom->querySelector('a[href="'.route('kitchen.shop', ['month' => '2027-12']).'"]'))->toBeNull();
    });

    it('月の形が違うか、開けない月なら、今月のお店の画面へ戻す', function (string $query): void {
        $this->get('/kitchen/shop?'.$query)->assertRedirect(route('kitchen.shop'));
    })->with([
        '13 月' => ['month=2026-13'],
        '0 月' => ['month=2026-00'],
        '日まで付く' => ['month=2026-12-01'],
        '字' => ['month=abc'],
        '配列' => ['month[]=2026-12'],
        '前の月' => ['month=2026-10'],
        '13 か月先' => ['month=2027-12'],
    ]);

    it('祝日の表に無い年の月も開け、祝日がまだ入っていないことを出す', function (): void {
        $year = (int) substr(JpHolidays::coveredUntil(), 0, 4) + 1;
        $this->travelTo(CarbonImmutable::parse(($year - 1).'-06-10 03:00:00', 'UTC'));

        $dom = shopCalendarGet('?month='.$year.'-01');

        expect($dom->querySelectorAll('a.k-cal__day'))->toHaveCount(31)
            ->and(trim((string) $dom->querySelector('.k-cal details.tip .tip-box')?->textContent))->toBe('この年の祝日はまだ入っていません');

        $this->get('/kitchen/shop?month='.($year - 1).'-06')->assertStatus(200)
            ->assertDontSee('この年の祝日はまだ入っていません');
    });

    it('ログインしていなければ、ログインへ戻す', function (): void {
        auth('kitchen')->logout();

        $this->get('/kitchen/shop?month=2026-12')->assertRedirect('/kitchen/login');
    });
});

describe('前の休業日の画面', function (): void {
    it('/kitchen/closures は同じ月のお店の画面へ移す', function (string $query, string $to): void {
        $this->get('/kitchen/closures'.$query)->assertStatus(301)->assertRedirect($to);
    })->with([
        '月なし' => ['', '/kitchen/shop'],
        '月つき' => ['?month=2026-12', '/kitchen/shop?month=2026-12'],
    ]);

    it('前の書き込みの口は無い', function (string $path): void {
        $this->post($path, ['date' => '2026-12-04', 'closed' => '1', 'month' => '2026-11'])->assertStatus(404);

        expect(KitchenClosure::query()->withoutGlobalScopes()->count())->toBe(0);
    })->with([
        '1 日' => ['/kitchen/closures/toggle'],
        '祝日' => ['/kitchen/closures/holidays'],
    ]);
});
