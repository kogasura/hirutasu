<?php

declare(strict_types=1);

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

    it('月の形が違うか、開けない月なら、今月のお店の画面へ戻す', function (string $query): void {
        $this->get('/kitchen/shop?'.$query)->assertRedirect(route('kitchen.shop'));
    })->with([
        '前の月' => ['month=2026-10'],
    ]);
});
