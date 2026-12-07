<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\BusinessWeekdays;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\KitchenClosure;
use App\Models\Scopes\KitchenScope;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 毎週の休み（設計書 §6-2 K-9・§13-2・D-63）を、オーナーの組の HTTP で確かめる。
| 店 A（月〜金だけ営業）のオーナーでログインする。店 B は変わらないことも見る。
| 注文のある曜日を休みにしても受付が続くこと（D-45）は ClosuresWithOrdersTest で見る。
*/

/** @return array<string, mixed> */
function shopWeekdaysKitchen(Kitchen $kitchen): array
{
    return Kitchen::query()->findOrFail($kitchen->id)->only(['business_weekdays', 'closed_days_text']);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 15:30:00', 'UTC'));
    $this->kitchen = Kitchen::factory()->create([
        'name' => 'おんたけ弁当',
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits(),
        'closed_days_text' => '土曜・日曜',
    ]);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create(['business_weekdays' => 127]);
    $this->actingAs($this->owner, 'kitchen');
});

it('月〜日の 7 行に休むのチェックを出し、毎週の休みの曜日に入れ、戻るはお店', function (): void {
    $dom = HTMLDocument::createFromString((string) $this->get('/kitchen/shop/weekdays')->assertStatus(200)->getContent(), LIBXML_NOERROR);
    $boxes = $dom->querySelectorAll('form[action="'.route('kitchen.shop.weekdays.update').'"] input[type="checkbox"][name="closed_weekdays[]"]');

    expect(trim((string) $dom->querySelector('h1')?->textContent))->toBe('毎週の休み')
        ->and($boxes)->toHaveCount(7)
        ->and(array_map(fn ($box): string => (string) $box->getAttribute('value'), iterator_to_array($boxes)))->toBe(['1', '2', '3', '4', '5', '6', '7'])
        ->and(array_map(fn ($box): bool => $box->hasAttribute('checked'), iterator_to_array($boxes)))->toBe([false, false, false, false, false, true, true])
        ->and(array_map(fn ($label): string => trim((string) $label->textContent), iterator_to_array($dom->querySelectorAll('form label[for^="f-closed_weekdays-"]'))))
        ->toBe(['月曜', '火曜', '水曜', '木曜', '金曜', '土曜', '日曜'])
        ->and($dom->querySelector('a[href="'.route('kitchen.shop').'"]'))->not->toBeNull();
});

it('休む曜日を保存し、変えた項目だけを監査に書き、知らせを付けて戻す。例外の行と定休日の文は触らない', function (): void {
    $row = KitchenClosure::factory()->open()->create(['kitchen_id' => $this->kitchen->id, 'date' => '2026-12-05']);

    $this->put('/kitchen/shop/weekdays', ['closed_weekdays' => ['3', '7']])
        ->assertRedirect(route('kitchen.shop.weekdays'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('notice', ['for' => 'weekdays', 'text' => '保存しました', 'undo' => null, 'tone' => 'ok']);

    expect(shopWeekdaysKitchen($this->kitchen))->toBe([
        'business_weekdays' => BusinessWeekdays::fromIsoDays([1, 2, 4, 5, 6])->toBits(),
        'closed_days_text' => '土曜・日曜',
    ])
        ->and(Kitchen::query()->findOrFail($this->otherKitchen->id)->business_weekdays)->toBe(127)
        ->and(KitchenClosure::query()->withoutGlobalScope(KitchenScope::class)->sole()->only(['id', 'is_open']))->toBe(['id' => $row->id, 'is_open' => true]);

    // JSON の列はキーを並べ替えるので、順を見ない
    expect(AuditLog::query()->get()->map(fn (AuditLog $log): array => [$log->action, $log->actor_type, $log->actor_id, $log->target_type, $log->target_id, $log->metadata])->all())
        ->toEqual([
            ['kitchen.shop_updated', ActorType::KitchenOwner, $this->owner->id, 'kitchen', (string) $this->kitchen->id, ['detail' => ['changed' => ['business_weekdays']]]],
        ]);

    // 戻った画面は、保存した曜日に入っている（ログインの組が持つ店の行を読み直す）
    $dom = HTMLDocument::createFromString((string) $this->actingAs($this->owner->refresh(), 'kitchen')->get('/kitchen/shop/weekdays')->getContent(), LIBXML_NOERROR);
    expect(array_map(fn ($box): bool => $box->hasAttribute('checked'), iterator_to_array($dom->querySelectorAll('input[name="closed_weekdays[]"]'))))
        ->toBe([false, false, true, false, false, false, true])
        ->and(trim((string) $dom->querySelector('.notice')?->textContent))->toBe('保存しました');
});

it('チェックが無ければ毎日営業にし、全部なら毎日休みにする', function (array $input, int $bits): void {
    $this->put('/kitchen/shop/weekdays', $input)->assertSessionHasNoErrors();

    expect(shopWeekdaysKitchen($this->kitchen)['business_weekdays'])->toBe($bits);
})->with([
    '無し' => [[], 127],
    '全部' => [['closed_weekdays' => ['1', '2', '3', '4', '5', '6', '7']], 0],
]);

it('変わらなければ監査を書かない', function (): void {
    $this->put('/kitchen/shop/weekdays', ['closed_weekdays' => ['6', '7']])
        ->assertSessionHas('notice.text', '保存しました');

    expect(AuditLog::query()->count())->toBe(0);
});

it('曜日の形が違えば戻して誤りを出し、何も書かない', function (array $input): void {
    $this->from('/kitchen/shop/weekdays')->followingRedirects()->put('/kitchen/shop/weekdays', $input)
        ->assertOk()
        ->assertSee('<p class="error" id="f-closed_weekdays-err">＊休む曜日を選び直してください</p>', false);

    expect(shopWeekdaysKitchen($this->kitchen)['business_weekdays'])->toBe(BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits())
        ->and(AuditLog::query()->count())->toBe(0);
})->with([
    '0' => [['closed_weekdays' => ['0']]],
    '8' => [['closed_weekdays' => ['8']]],
    '字' => [['closed_weekdays' => ['月']]],
    '配列でない' => [['closed_weekdays' => '1']],
    '8 つ' => [['closed_weekdays' => ['1', '2', '3', '4', '5', '6', '7', '1']]],
]);

it('ログインしていなければ、ログインへ戻し、書かない', function (): void {
    auth('kitchen')->logout();

    $this->get('/kitchen/shop/weekdays')->assertRedirect('/kitchen/login');
    $this->put('/kitchen/shop/weekdays', ['closed_weekdays' => ['1']])->assertRedirect('/kitchen/login');

    expect(shopWeekdaysKitchen($this->kitchen)['business_weekdays'])->toBe(BusinessWeekdays::fromIsoDays([1, 2, 3, 4, 5])->toBits());
});
