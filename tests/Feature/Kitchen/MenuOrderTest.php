<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| メニューの並び順（一覧で動かして決める・ユーザーの決定 2026-12-06・D-59）を、オーナーの組の HTTP で確かめる。
| 並べ替え（POST /kitchen/menu/order・一覧は fetch で JSON の要求を送り 204・JSON でない要求は一覧へ戻す・token が無ければ 419）・
| 一覧の取っ手・足した品目がいちばん下に来ること・足す・直すで並び順を受けないこと。
| 店 A のオーナーでログインする。テストの中は店の文脈が無いので、品目は scope を外して引く。
*/

/**
 * 店の品目を作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function menuOrderItem(Kitchen $kitchen, string $name, int $sortOrder, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'name' => $name, 'sort_order' => $sortOrder] + $attributes);
}

/**
 * 品目の id → 並び順（scope を外し、消した行も含む）。
 *
 * @return array<int, int>
 */
function menuOrderSorts(): array
{
    return MenuItem::query()->withoutGlobalScope(KitchenScope::class)->withTrashed()
        ->orderBy('id')->pluck('sort_order', 'id')->all();
}

/**
 * 店の品目の id を、並び順 → id の順に並べた物（消した行は除く）。
 *
 * @return list<int>
 */
function menuOrderIds(Kitchen $kitchen): array
{
    return MenuItem::query()->withoutGlobalScope(KitchenScope::class)
        ->where('kitchen_id', $kitchen->id)->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
}

function menuOrderDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');

    $this->a = menuOrderItem($this->kitchen, '唐揚げ弁当', 1);
    $this->b = menuOrderItem($this->kitchen, '焼き鮭弁当', 2);
    $this->c = menuOrderItem($this->kitchen, '朴葉みそ弁当', 3);
});

describe('並べ替え', function (): void {
    it('JSON の要求（一覧の fetch）は、送った順に 1 から振り直し、監査を店に 1 行書いて、204 を返す（知らせは出さない）', function (): void {
        $this->postJson(route('kitchen.menu.order'), ['ids' => [(string) $this->c->id, (string) $this->a->id, (string) $this->b->id]])
            ->assertNoContent()
            ->assertSessionMissing('notice');

        expect(menuOrderSorts())->toBe([$this->a->id => 2, $this->b->id => 3, $this->c->id => 1]);

        $log = AuditLog::query()->sole();
        expect($log->action)->toBe('menu_item.reordered')
            ->and($log->actor_type)->toBe(ActorType::KitchenOwner)
            ->and($log->actor_id)->toBe($this->owner->id)
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $this->kitchen->id)
            // 品名は書かない。新しい順の id だけ
            ->and($log->metadata)->toBe(['detail' => ['order' => [$this->c->id, $this->a->id, $this->b->id]]]);

        // 一覧はその順で出し、知らせは出さない
        $dom = menuOrderDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());
        $names = array_map(fn ($node): string => trim((string) $node->textContent), iterator_to_array($dom->querySelectorAll('.list .name')));
        expect($names)->toBe(['朴葉みそ弁当', '唐揚げ弁当', '焼き鮭弁当'])
            ->and($dom->querySelector('.notice'))->toBeNull();
    });

    it('JSON の要求は、ほかの店の id を無視し、ほかの店の品目を変えない', function (): void {
        $other = menuOrderItem($this->otherKitchen, 'よその店の弁当', 7);

        $this->postJson(route('kitchen.menu.order'), ['ids' => [(string) $other->id, (string) $this->b->id, (string) $this->a->id, (string) $this->c->id]])
            ->assertNoContent();

        expect(menuOrderIds($this->kitchen))->toBe([$this->b->id, $this->a->id, $this->c->id])
            ->and(menuOrderSorts()[$other->id])->toBe(7)
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['order' => [$this->b->id, $this->a->id, $this->c->id]]]);
    });

    it('送らなかった品目（別のタブで足した物など）は、送った物の後ろにいまの順のまま並べる', function (): void {
        $d = menuOrderItem($this->kitchen, '生姜焼き弁当', 4);

        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->c->id, (string) $this->a->id]])
            ->assertRedirect(route('kitchen.menu'));

        expect(menuOrderIds($this->kitchen))->toBe([$this->c->id, $this->a->id, $this->b->id, $d->id])
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['order' => [$this->c->id, $this->a->id, $this->b->id, $d->id]]]);
    });
});

describe('並べ替えの入力の断り', function (): void {
    it(':dataset は 422 で、並び順も監査も変えない（JSON の要求には JSON で返す）', function (mixed $ids): void {
        $this->post(route('kitchen.menu.order'), ['ids' => $ids])->assertStatus(422);
        $this->postJson(route('kitchen.menu.order'), ['ids' => $ids])
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);

        expect(menuOrderSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '数字でない' => [['abc']],
        '201 個' => [array_map(strval(...), range(1, 201))],
    ]);

    it('CSRF の token が無ければ 419 で、並び順を変えない', function (): void {
        // テストの間は Laravel が CSRF の検査を外すので、local にして効かせる
        $this->app['env'] = 'local';

        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->c->id]])->assertStatus(419);
        // 一覧の fetch（JSON の要求）には JSON で返す
        $this->postJson(route('kitchen.menu.order'), ['ids' => [(string) $this->c->id]])
            ->assertStatus(419)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('message', 'CSRF token mismatch.');

        expect(menuOrderSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(0);
    });
});

describe('一覧の取っ手', function (): void {
    it('品目ごとに取っ手を出し、送り先と CSRF の token を menuSort に渡す（隠した form は置かない）', function (): void {
        $dom = menuOrderDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());

        $grips = iterator_to_array($dom->querySelectorAll('.list > li.menu-item button.menu-grip[type="button"]'));
        expect(array_map(fn ($node): string => trim((string) $node->querySelector('.sr')?->textContent), $grips))
            ->toBe(['唐揚げ弁当を動かす', '焼き鮭弁当を動かす', '朴葉みそ弁当を動かす'])
            // 取っ手は横線 3 本（≡）の印で、リンクの外（行の右の端）に置く（D-60）
            ->and($grips[0]->querySelector('svg use')?->getAttribute('href'))->toBe('#i-grip')
            ->and($dom->querySelector('symbol#i-grip'))->not->toBeNull()
            ->and($dom->querySelector('symbol#i-move'))->toBeNull()
            ->and($dom->querySelector('a .menu-grip'))->toBeNull()
            ->and(array_map(fn ($node): bool => $node->nextElementSibling === null, $grips))->toBe([true, true, true])
            // 使い方は 1 か所に置き（読み上げだけ）、全部の取っ手から指す
            ->and(array_map(fn ($node): ?string => $node->getAttribute('aria-describedby'), $grips))->toBe(['menu-sort-help', 'menu-sort-help', 'menu-sort-help'])
            ->and($dom->querySelectorAll('#menu-sort-help')->length)->toBe(1)
            ->and($dom->querySelector('#menu-sort-help')?->getAttribute('class'))->toBe('sr')
            ->and(trim((string) $dom->querySelector('#menu-sort-help')?->textContent))->toBe('指で上下に動かします。キーボードは上下の矢印で動かし、Enter で保存します');

        $sort = $dom->querySelector('[x-data="menuSort"]');
        $rows = iterator_to_array($sort?->querySelectorAll('ul.list > li.menu-item') ?? []);

        expect($sort?->getAttribute('data-url'))->toBe(route('kitchen.menu.order'))
            ->and($sort?->getAttribute('data-token'))->not->toBe('')
            ->and(array_map(fn ($node): ?string => $node->getAttribute('data-id'), $rows))->toBe([(string) $this->a->id, (string) $this->b->id, (string) $this->c->id])
            ->and($dom->querySelector('form[action="'.route('kitchen.menu.order').'"]'))->toBeNull()
            // 保存できなかった知らせは、出すときに入れる（読み込んだときは無い）
            ->and((string) $sort?->querySelector('template[x-if="failed"]')?->innerHTML)->toContain('role="alert"', '並び順を保存できませんでした。もう一度動かしてください')
            // 419・401 は動かし直しても通らないので、開き直しを促す
            ->and((string) $sort?->querySelector('template[x-if="expired"]')?->innerHTML)->toContain('role="alert"', '時間がたったので保存できませんでした。画面を開き直してください')
            ->and($dom->querySelector('[role="alert"]'))->toBeNull();
    });
});

describe('足す・直すと並び順', function (): void {
    it('足した品目は、いま並んでいる品目のいちばん下に来る（消した品目の並び順は数えない）', function (): void {
        menuOrderItem($this->kitchen, '消した弁当', 9)->delete();
        // ほかの店の並び順も数えない
        menuOrderItem($this->otherKitchen, 'よその店の弁当', 20);

        $this->post('/kitchen/menu', ['name' => '生姜焼き弁当', 'unit_price' => '700'])
            ->assertRedirect(route('kitchen.menu'));

        $added = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->where('name', '生姜焼き弁当')->sole();
        expect($added->sort_order)->toBe(4)
            ->and(menuOrderIds($this->kitchen))->toBe([$this->a->id, $this->b->id, $this->c->id, $added->id])
            ->and(AuditLog::query()->sole()->metadata)->toEqual(['detail' => ['unitPrice' => 700, 'taxCategory' => 'REDUCED', 'sortOrder' => 4, 'dailyLimit' => null]]);
    });

    it('足す・直すで並び順を送られても受けない', function (): void {
        $this->post('/kitchen/menu', ['name' => '生姜焼き弁当', 'unit_price' => '700', 'sort_order' => '0'])
            ->assertRedirect(route('kitchen.menu'));
        $this->put(route('kitchen.menu.update', ['menuItem' => $this->c->id]), ['name' => '朴葉みそ弁当', 'unit_price' => '800', 'sort_order' => '0'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu.show', ['menuItem' => $this->c->id]));

        $added = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->where('name', '生姜焼き弁当')->sole();
        expect($added->sort_order)->toBe(4)
            ->and($this->c->refresh()->sort_order)->toBe(3)
            ->and($this->c->unit_price)->toBe(800);
    });
});
