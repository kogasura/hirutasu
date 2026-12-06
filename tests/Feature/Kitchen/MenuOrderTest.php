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
| 並べ替え（POST /kitchen/menu/order・一覧は fetch で JSON の要求を送り 204・JSON でない要求は一覧へ戻す）・
| 一覧の取っ手と SortableJS・足した品目がいちばん下に来ること・直すで並び順が変わらないこと。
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

    it('JSON の要求で順が変わらなければ、書かず、監査も残さずに 204 を返す', function (): void {
        $this->postJson(route('kitchen.menu.order'), ['ids' => [(string) $this->a->id, (string) $this->b->id, (string) $this->c->id]])
            ->assertNoContent();

        expect(menuOrderSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('JSON でない要求は、送った順に 1 から振り直し、監査を店に 1 行書いて、一覧へ戻す（知らせは出さない）', function (): void {
        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->c->id, (string) $this->a->id, (string) $this->b->id]])
            ->assertRedirect(route('kitchen.menu'))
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
    });

    it('送らなかった品目（別のタブで足した物など）は、送った物の後ろにいまの順のまま並べる', function (): void {
        $d = menuOrderItem($this->kitchen, '生姜焼き弁当', 4);

        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->c->id, (string) $this->a->id]])
            ->assertRedirect(route('kitchen.menu'));

        expect(menuOrderIds($this->kitchen))->toBe([$this->c->id, $this->a->id, $this->b->id, $d->id])
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['order' => [$this->c->id, $this->a->id, $this->b->id, $d->id]]]);
    });

    it('ほかの店の id は無視し、ほかの店の品目を変えない', function (): void {
        $other = menuOrderItem($this->otherKitchen, 'よその店の弁当', 7);

        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $other->id, (string) $this->b->id, (string) $this->a->id, (string) $this->c->id]])
            ->assertRedirect(route('kitchen.menu'));

        expect(menuOrderIds($this->kitchen))->toBe([$this->b->id, $this->a->id, $this->c->id])
            ->and(menuOrderSorts()[$other->id])->toBe(7)
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['order' => [$this->b->id, $this->a->id, $this->c->id]]]);
    });

    it('消した品目の id は無視し、消した品目の並び順を変えない', function (): void {
        $this->b->delete();

        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->b->id, (string) $this->c->id, (string) $this->a->id]])
            ->assertRedirect(route('kitchen.menu'));

        expect(menuOrderSorts())->toBe([$this->a->id => 2, $this->b->id => 2, $this->c->id => 1])
            ->and(AuditLog::query()->sole()->metadata)->toBe(['detail' => ['order' => [$this->c->id, $this->a->id]]]);
    });

    it('変わった行だけを書く', function (): void {
        $before = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->pluck('updated_at', 'id');
        $this->travel(1)->minutes();

        // a と b を入れ替える。c は 3 のまま
        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->b->id, (string) $this->a->id, (string) $this->c->id]])
            ->assertRedirect(route('kitchen.menu'));

        $after = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->pluck('updated_at', 'id');
        expect($after[$this->a->id]->eq($before[$this->a->id]))->toBeFalse()
            ->and($after[$this->b->id]->eq($before[$this->b->id]))->toBeFalse()
            ->and($after[$this->c->id]->eq($before[$this->c->id]))->toBeTrue();
    });

    it('JSON でない要求で順が変わらなければ、書かず、監査も残さずに一覧へ戻す', function (): void {
        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->a->id, (string) $this->b->id, (string) $this->c->id]])
            ->assertRedirect(route('kitchen.menu'))
            ->assertSessionMissing('notice');

        expect(menuOrderSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('並び順が前の形（全部 0）でも、送った順に 1 から振り直す', function (): void {
        foreach ([$this->a, $this->b, $this->c] as $item) {
            $item->forceFill(['sort_order' => 0])->save();
        }

        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->a->id, (string) $this->b->id, (string) $this->c->id]])
            ->assertRedirect(route('kitchen.menu'));

        expect(menuOrderSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(1);
    });
});

describe('並べ替えの入力の断り', function (): void {
    it(':dataset は 422 で、並び順も監査も変えない（JSON の要求には JSON で返す）', function (mixed $ids): void {
        $this->post(route('kitchen.menu.order'), $ids === null ? [] : ['ids' => $ids])->assertStatus(422);
        $this->postJson(route('kitchen.menu.order'), $ids === null ? [] : ['ids' => $ids])
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);

        expect(menuOrderSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '無い' => [null],
        '空の配列' => [[]],
        '配列でない' => ['1,2,3'],
        '0' => [['0']],
        '負' => [['-1']],
        '小数' => [['1.5']],
        '頭が 0' => [['01']],
        '数字でない' => [['abc']],
        '中に空白' => [['1 2']],
        '空' => [['']],
        '要素が配列' => [[['1']]],
        '19 桁' => [['1000000000000000000']],
        '重なる' => [['1', '2', '1']],
        '鍵つき（list でない）' => [['x' => '1']],
        '201 個' => [array_map(strval(...), range(1, 201))],
    ]);

    it('200 個までは受ける', function (): void {
        // 足りない分は無い id（無視される）で埋める
        $ids = [(string) $this->c->id, ...array_map(strval(...), range(1_000_001, 1_000_199))];

        $this->post(route('kitchen.menu.order'), ['ids' => $ids])->assertRedirect(route('kitchen.menu'));

        expect(menuOrderIds($this->kitchen))->toBe([$this->c->id, $this->a->id, $this->b->id]);
    });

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

    it('ログインしていなければ、ログインへ戻し、並び順を変えない', function (): void {
        auth('kitchen')->logout();

        $this->post(route('kitchen.menu.order'), ['ids' => [(string) $this->c->id]])->assertRedirect('/kitchen/login');
        // 一覧の fetch（JSON の要求）には 401 を返す（ログインの画面へ移さない）
        $this->postJson(route('kitchen.menu.order'), ['ids' => [(string) $this->c->id]])->assertUnauthorized();

        expect(menuOrderSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3]);
    });
});

describe('一覧の取っ手', function (): void {
    it('品目ごとに取っ手を出し、送り先と CSRF の token を menuSort に渡す（隠した form は置かない）', function (): void {
        $dom = menuOrderDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());

        $grips = iterator_to_array($dom->querySelectorAll('.list > li.menu-item button.menu-grip[type="button"]'));
        expect(array_map(fn ($node): string => trim((string) $node->querySelector('.sr')?->textContent), $grips))
            ->toBe(['唐揚げ弁当を動かす', '焼き鮭弁当を動かす', '朴葉みそ弁当を動かす'])
            ->and($grips[0]->querySelector('svg use')?->getAttribute('href'))->toBe('#i-move')
            ->and($dom->querySelector('symbol#i-move'))->not->toBeNull()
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

    it('品目ごとの「↑」「↓」と、動かした知らせは出さない（D-59）', function (): void {
        $dom = menuOrderDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());

        expect($dom->querySelector('button[name="direction"]'))->toBeNull()
            ->and($dom->querySelector('form[action$="/move"]'))->toBeNull()
            ->and($dom->querySelector('.notice'))->toBeNull();

        // 行の中は、取っ手・写真・品名と値段・出す／休み・直すの順
        $classes = array_map(
            fn ($node): string => (string) $node->getAttribute('class'),
            iterator_to_array($dom->querySelector('.list > li.menu-item')?->children ?? []),
        );
        expect($classes)->toBe(['menu-grip', 'menu-pic', 'menu-item__info', 'menu-item__serve', 'btn btn--text menu-edit']);
    });

    it('一覧でだけ SortableJS を、部品の JS の後・Alpine の本体の前に読む', function (): void {
        $html = (string) $this->get('/kitchen/menu')->assertStatus(200)->getContent();
        $sortable = glob(public_path('js/vendor/sortablejs-*.min.js')) ?: [];
        expect($sortable)->toHaveCount(1);

        $path = 'js/vendor/'.basename($sortable[0]);
        expect($html)->toContain('<script src="/'.$path.'?v='.filemtime(public_path($path)).'" defer></script>');

        $positions = array_map(
            fn (string $file): int|false => strpos($html, $file),
            ['/js/app.js', '/js/menu-sort.js', '/js/order.js', '/js/vendor/sortablejs-', '/js/vendor/alpinejs-csp-'],
        );
        $sorted = $positions;
        sort($sorted);

        expect($positions)->each->toBeInt()
            ->and($positions)->toBe($sorted);

        // ほかの画面（弁当を足す）では読まない
        $this->get(route('kitchen.menu.create'))->assertStatus(200)->assertDontSee('/js/vendor/sortablejs-', false);
    });

    it('品目が 1 つのときは、動かす先が無いので取っ手を出さず、取っ手の列も置かない', function (): void {
        $this->b->delete();
        $this->c->delete();

        $dom = menuOrderDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());
        $row = $dom->querySelector('.list > li.menu-item');

        expect($dom->querySelectorAll('.list > li.menu-item')->length)->toBe(1)
            ->and($dom->querySelector('.menu-grip'))->toBeNull()
            ->and($row?->getAttribute('class'))->toBe('menu-item menu-item--single')
            ->and(trim((string) $row?->querySelector('.name')?->textContent))->toBe('唐揚げ弁当');
    });

    it('品目が 2 つ以上なら、全部の行に取っ手を出す（1 つのときの形にしない）', function (): void {
        $this->c->delete();

        $dom = menuOrderDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());

        expect($dom->querySelectorAll('.list > li.menu-item > .menu-grip')->length)->toBe(2)
            ->and($dom->querySelector('.menu-item--single'))->toBeNull();
    });

    it('品目が無いときは、取っ手も並べ替えの部品も出さない', function (): void {
        foreach ([$this->a, $this->b, $this->c] as $item) {
            $item->delete();
        }

        $dom = menuOrderDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());

        expect($dom->querySelector('.menu-grip'))->toBeNull()
            ->and($dom->querySelector('[x-data="menuSort"]'))->toBeNull();
    });
});

describe('足す・直すと並び順', function (): void {
    it('足した品目は、いま並んでいる品目のいちばん下に来る（消した品目の並び順は数えない）', function (): void {
        menuOrderItem($this->kitchen, '消した弁当', 9)->delete();
        // ほかの店の並び順も数えない
        menuOrderItem($this->otherKitchen, 'よその店の弁当', 20);

        $this->post('/kitchen/menu', ['name' => '生姜焼き弁当', 'unit_price' => '700', 'tax_category' => 'REDUCED'])
            ->assertRedirect(route('kitchen.menu'));

        $added = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->where('name', '生姜焼き弁当')->sole();
        expect($added->sort_order)->toBe(4)
            ->and(menuOrderIds($this->kitchen))->toBe([$this->a->id, $this->b->id, $this->c->id, $added->id])
            ->and(AuditLog::query()->sole()->metadata)->toEqual(['detail' => ['unitPrice' => 700, 'taxCategory' => 'REDUCED', 'sortOrder' => 4]]);
    });

    it('足す・直すで並び順を送られても受けない', function (): void {
        $this->post('/kitchen/menu', ['name' => '生姜焼き弁当', 'unit_price' => '700', 'tax_category' => 'REDUCED', 'sort_order' => '0'])
            ->assertRedirect(route('kitchen.menu'));
        $this->put(route('kitchen.menu.update', ['menuItem' => $this->c->id]), ['name' => '朴葉みそ弁当', 'unit_price' => '800', 'tax_category' => 'REDUCED', 'sort_order' => '0'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu'));

        $added = MenuItem::query()->withoutGlobalScope(KitchenScope::class)->where('name', '生姜焼き弁当')->sole();
        expect($added->sort_order)->toBe(4)
            ->and($this->c->refresh()->sort_order)->toBe(3)
            ->and($this->c->unit_price)->toBe(800);
    });

    it('足す画面と直す画面に、並び順の欄を出さない', function (): void {
        foreach ([route('kitchen.menu.create'), route('kitchen.menu.edit', ['menuItem' => $this->a->id])] as $url) {
            $response = $this->get($url)->assertStatus(200);

            expect(menuOrderDom((string) $response->getContent())->querySelector('#f-sort_order'))->toBeNull();
            $response->assertDontSee('並び順');
        }
    });
});
