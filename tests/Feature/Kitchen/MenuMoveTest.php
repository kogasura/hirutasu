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
| 品目を ↑↓ のボタンで 1 つ動かす（POST /kitchen/menu/{menuItem}/move・ユーザーの決定 2026-12-06）を、オーナーの組の HTTP で確かめる。
| 一覧の ↑↓ の form と、端の扱い（いちばん上の ↑・いちばん下の ↓ は出さず空きを置く）・戻り先（フォーカスを置くボタン）と知らせも見る。
| 店 A のオーナーでログインする。テストの中は店の文脈が無いので、品目は scope を外して引く。
*/

/**
 * 店の品目を作る。
 */
function menuMoveItem(Kitchen $kitchen, string $name, int $sortOrder): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id, 'name' => $name, 'sort_order' => $sortOrder]);
}

/**
 * 品目の id → 並び順（scope を外し、消した行も含む）。
 *
 * @return array<int, int>
 */
function menuMoveSorts(): array
{
    return MenuItem::query()->withoutGlobalScope(KitchenScope::class)->withTrashed()
        ->orderBy('id')->pluck('sort_order', 'id')->all();
}

/**
 * 店の品目の id を、並び順 → id の順に並べた物（消した行は除く）。
 *
 * @return list<int>
 */
function menuMoveIds(Kitchen $kitchen): array
{
    return MenuItem::query()->withoutGlobalScope(KitchenScope::class)
        ->where('kitchen_id', $kitchen->id)->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
}

function menuMoveDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

function menuMoveUrl(MenuItem $item): string
{
    return route('kitchen.menu.move', ['menuItem' => $item->id]);
}

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create();
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');

    $this->a = menuMoveItem($this->kitchen, '唐揚げ弁当', 1);
    $this->b = menuMoveItem($this->kitchen, '焼き鮭弁当', 2);
    $this->c = menuMoveItem($this->kitchen, '朴葉みそ弁当', 3);
});

describe('1 つ動かす', function (): void {
    it('上へで 1 つ上と入れ替え、監査を店に 1 行書き、その品目の所へ戻して知らせを出す', function (): void {
        $this->post(menuMoveUrl($this->c), ['direction' => 'up'])
            ->assertRedirect(route('kitchen.menu').'#menu-move-'.$this->c->id)
            ->assertSessionHas('notice', [
                'for' => 'menu-move-'.$this->c->id,
                'item' => $this->c->id,
                'text' => '朴葉みそ弁当を上へ動かしました',
                'tone' => 'ok',
                'focus' => 'up',
            ]);

        expect(menuMoveIds($this->kitchen))->toBe([$this->a->id, $this->c->id, $this->b->id]);

        $log = AuditLog::query()->sole();
        expect($log->action)->toBe('menu_item.reordered')
            ->and($log->actor_type)->toBe(ActorType::KitchenOwner)
            ->and($log->actor_id)->toBe($this->owner->id)
            ->and($log->target_type)->toBe('kitchen')
            ->and($log->target_id)->toBe((string) $this->kitchen->id)
            ->and($log->metadata)->toBe(['detail' => ['order' => [$this->a->id, $this->c->id, $this->b->id]]]);
    });

    it('下へで 1 つ下と入れ替える', function (): void {
        $this->post(menuMoveUrl($this->a), ['direction' => 'down'])
            ->assertRedirect(route('kitchen.menu').'#menu-move-'.$this->a->id)
            ->assertSessionHas('notice.text', '唐揚げ弁当を下へ動かしました')
            ->assertSessionHas('notice.focus', 'down');

        expect(menuMoveSorts())->toBe([$this->a->id => 2, $this->b->id => 1, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(1);
    });

    it('端（いちばん上の上へ・いちばん下の下へ）では何も変えず、監査も残さず、そう知らせる', function (string $which, string $direction, string $text): void {
        $item = $this->{$which};

        $this->post(menuMoveUrl($item), ['direction' => $direction])
            ->assertRedirect(route('kitchen.menu').'#menu-move-'.$item->id)
            ->assertSessionHas('notice.text', $text)
            ->assertSessionHas('notice.tone', 'quiet');

        expect(menuMoveSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        'いちばん上の上へ' => ['a', 'up', '唐揚げ弁当はもういちばん上です'],
        'いちばん下の下へ' => ['c', 'down', '朴葉みそ弁当はもういちばん下です'],
    ]);

    it('休みの品目も動かせる', function (): void {
        $this->b->forceFill(['is_resting' => true])->save();

        $this->post(menuMoveUrl($this->b), ['direction' => 'up'])
            ->assertRedirect(route('kitchen.menu').'#menu-move-'.$this->b->id)
            ->assertSessionHas('notice.text', '焼き鮭弁当を上へ動かしました');

        expect(menuMoveIds($this->kitchen))->toBe([$this->b->id, $this->a->id, $this->c->id])
            ->and(AuditLog::query()->count())->toBe(1);
    });

    it('いまの順（並び順 → id）で隣を決め、消した品目は数えない', function (): void {
        // 並び順が同じなら id の順。消した品目は間に入らない
        $this->b->forceFill(['sort_order' => 1])->save();
        menuMoveItem($this->kitchen, '消した弁当', 2)->delete();

        $this->post(menuMoveUrl($this->c), ['direction' => 'up'])->assertRedirect();

        expect(menuMoveIds($this->kitchen))->toBe([$this->a->id, $this->c->id, $this->b->id]);
    });

    it('ほかの店の品目と消した品目は 404 で、並び順も監査も変えない', function (): void {
        $other = menuMoveItem($this->otherKitchen, 'よその店の弁当', 5);
        $this->b->delete();

        $this->post(menuMoveUrl($other), ['direction' => 'up'])->assertStatus(404);
        $this->post(menuMoveUrl($this->b), ['direction' => 'up'])->assertStatus(404);

        expect(menuMoveSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3, $other->id => 5])
            ->and(AuditLog::query()->count())->toBe(0);
    });
});

describe('1 つ動かすの断り', function (): void {
    it('direction が :dataset なら 422 で、並び順も監査も変えない', function (mixed $direction): void {
        $this->post(menuMoveUrl($this->b), $direction === null ? [] : ['direction' => $direction])->assertStatus(422);

        expect(menuMoveSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '無い' => [null],
        '空' => [''],
        '大文字' => ['UP'],
        'ほかの字' => ['left'],
        '配列' => [['up']],
    ]);

    it('CSRF の token が無ければ 419 で、並び順を変えない', function (): void {
        // テストの間は Laravel が CSRF の検査を外すので、local にして効かせる
        $this->app['env'] = 'local';

        $this->post(menuMoveUrl($this->b), ['direction' => 'up'])->assertStatus(419);

        expect(menuMoveSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3])
            ->and(AuditLog::query()->count())->toBe(0);
    });

    it('ログインしていなければ、ログインへ戻し、並び順を変えない', function (): void {
        auth('kitchen')->logout();

        $this->post(menuMoveUrl($this->b), ['direction' => 'up'])->assertRedirect('/kitchen/login');

        expect(menuMoveSorts())->toBe([$this->a->id => 1, $this->b->id => 2, $this->c->id => 3]);
    });
});

describe('一覧の ↑↓', function (): void {
    it('品目ごとに ↑↓ の form を出し、いちばん上の ↑ といちばん下の ↓ は出さずに空きを置く', function (): void {
        $dom = menuMoveDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());

        $buttons = function (MenuItem $item) use ($dom): array {
            $form = $dom->querySelector('#menu-item-'.$item->id.' form[action="'.menuMoveUrl($item).'"]');
            expect(strtoupper((string) $form?->getAttribute('method')))->toBe('POST')
                ->and($form?->querySelector('input[name="_token"]'))->not->toBeNull()
                ->and($form?->querySelectorAll('.menu-step--none[aria-hidden="true"]')->length)->toBe($item->is($this->b) ? 0 : 1);

            return array_map(fn ($node): array => [
                $node->getAttribute('value'),
                trim((string) $node->querySelector('.sr')?->textContent),
                $node->querySelector('svg use')?->getAttribute('href'),
            ], iterator_to_array($form?->querySelectorAll('button[type="submit"][name="direction"]') ?? []));
        };

        expect($buttons($this->a))->toBe([['down', '唐揚げ弁当を下へ', '#i-down']])
            ->and($buttons($this->b))->toBe([['up', '焼き鮭弁当を上へ', '#i-up'], ['down', '焼き鮭弁当を下へ', '#i-down']])
            ->and($buttons($this->c))->toBe([['up', '朴葉みそ弁当を上へ', '#i-up']])
            ->and($dom->querySelector('symbol#i-up'))->not->toBeNull()
            ->and($dom->querySelector('symbol#i-down'))->not->toBeNull()
            // 動かす前は、どのボタンも戻り先（#menu-move-{id}）にしない
            ->and($dom->querySelector('[id^="menu-move-"]:not(.notice)'))->toBeNull();
    });

    it('動かした後の一覧は、押した向きのボタンを戻り先（#menu-move-{id}）にし、そのボタンから品目の下の知らせを指す', function (): void {
        // c を上へ（a, c, b）。c は真ん中なので、↑ も ↓ もある
        $this->post(menuMoveUrl($this->c), ['direction' => 'up']);

        $dom = menuMoveDom((string) $this->withCookie((string) config('session.cookie'), session()->getId())
            ->get('/kitchen/menu')->assertStatus(200)->getContent());
        $focused = $dom->querySelectorAll('#menu-move-'.$this->c->id);
        $note = $dom->querySelector('#menu-item-'.$this->c->id.' .notice');

        expect($focused->length)->toBe(1)
            ->and($focused->item(0)?->getAttribute('value'))->toBe('up')
            ->and($focused->item(0)?->closest('li')?->getAttribute('id'))->toBe('menu-item-'.$this->c->id)
            ->and($note?->getAttribute('id'))->toBe('menu-move-note-'.$this->c->id)
            ->and($focused->item(0)?->getAttribute('aria-describedby'))->toBe('menu-move-note-'.$this->c->id)
            ->and(trim((string) $note?->querySelector('.grow')?->textContent))->toBe('朴葉みそ弁当を上へ動かしました')
            // この知らせは読み込みでフォーカスを取らない（ボタンに置く）
            ->and($note?->hasAttribute('x-data'))->toBeFalse()
            ->and($note?->getAttribute('role'))->toBe('status')
            // 「取り消す」は出さない
            ->and($note?->querySelector('form'))->toBeNull();
    });

    it('いちばん下へ着いて ↓ が無くなったら、↑ を戻り先にする', function (): void {
        $this->post(menuMoveUrl($this->b), ['direction' => 'down']);

        $dom = menuMoveDom((string) $this->withCookie((string) config('session.cookie'), session()->getId())
            ->get('/kitchen/menu')->assertStatus(200)->getContent());
        $focused = $dom->querySelector('#menu-move-'.$this->b->id);

        // b はいちばん下（a, c, b）
        expect(menuMoveIds($this->kitchen))->toBe([$this->a->id, $this->c->id, $this->b->id])
            ->and($focused?->getAttribute('value'))->toBe('up');
    });

    it('古いタブでいちばん上の品目に上へを送った後は、↓ を戻り先にする', function (): void {
        $this->post(menuMoveUrl($this->a), ['direction' => 'up'])->assertSessionHas('notice.tone', 'quiet');

        $dom = menuMoveDom((string) $this->withCookie((string) config('session.cookie'), session()->getId())
            ->get('/kitchen/menu')->assertStatus(200)->getContent());
        $focused = $dom->querySelectorAll('#menu-move-'.$this->a->id);

        expect($focused->length)->toBe(1)
            ->and($focused->item(0)?->getAttribute('value'))->toBe('down')
            ->and($focused->item(0)?->getAttribute('aria-describedby'))->toBe('menu-move-note-'.$this->a->id)
            ->and(trim((string) $dom->querySelector('#menu-move-note-'.$this->a->id.' .grow')?->textContent))->toBe('唐揚げ弁当はもういちばん上です');
    });

    it('品目が 1 つのときは ↑↓ が両方とも空きで、戻り先を知らせに付けてフォーカスを置けるようにする', function (): void {
        // 古いタブで b の ↑ を押す間に、ほかの品目が消えた
        $this->a->delete();
        $this->c->delete();
        $this->post(menuMoveUrl($this->b), ['direction' => 'up'])->assertSessionHas('notice.text', '焼き鮭弁当はもういちばん上です');

        $dom = menuMoveDom((string) $this->withCookie((string) config('session.cookie'), session()->getId())
            ->get('/kitchen/menu')->assertStatus(200)->getContent());
        $li = $dom->querySelector('#menu-item-'.$this->b->id);
        $target = $dom->querySelectorAll('#menu-move-'.$this->b->id);

        expect($li?->querySelectorAll('button[name="direction"]')->length)->toBe(0)
            ->and($li?->querySelectorAll('.menu-step--none')->length)->toBe(2)
            ->and($target->length)->toBe(1)
            ->and($target->item(0)?->getAttribute('class'))->toContain('notice')
            ->and($target->item(0)?->getAttribute('tabindex'))->toBe('-1')
            ->and($target->item(0)?->getAttribute('role'))->toBe('status')
            ->and(trim((string) $target->item(0)?->querySelector('.grow')?->textContent))->toBe('焼き鮭弁当はもういちばん上です');
    });
});
