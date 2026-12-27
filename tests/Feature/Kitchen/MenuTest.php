<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Menu\DailyLimit;
use App\Domain\Menu\TaxCategory;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Scopes\KitchenScope;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| メニューの品目（設計書 §6-2 K-5・Q-43・§13-2）を、オーナーの組の HTTP で確かめる。
| 店 A のオーナーでログインする。送られた店の id を使わないことも見る。
| テストの中は店の文脈が無いので、品目は scope を外して引く。
*/

/**
 * 品目を scope を外して引く（消した行も含む）。
 *
 * @return Builder<MenuItem>
 */
function menuTestItems(): Builder
{
    return MenuItem::query()->withoutGlobalScope(KitchenScope::class)->withTrashed();
}

/**
 * 店の品目を作る。
 *
 * @param  array<string, mixed>  $attributes
 */
function menuTestItem(Kitchen $kitchen, array $attributes = []): MenuItem
{
    return MenuItem::factory()->create(['kitchen_id' => $kitchen->id] + $attributes);
}

function menuTestDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

/**
 * 正しい入力（足す・直すの form の形）。
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function menuTestInput(array $overrides = []): array
{
    return $overrides + [
        'name' => '唐揚げ弁当',
        'unit_price' => '650',
    ];
}

/**
 * 監査がちょうど 1 行で、その操作・オーナー・品目を指すことを確かめて、その行を返す。
 */
function menuTestAudit(string $action, KitchenAccount $owner, MenuItem $item): AuditLog
{
    $log = AuditLog::query()->sole();
    expect($log->action)->toBe($action)
        ->and($log->actor_type)->toBe(ActorType::KitchenOwner)
        ->and($log->actor_id)->toBe($owner->id)
        ->and($log->target_type)->toBe('menu_item')
        ->and($log->target_id)->toBe((string) $item->id);

    return $log;
}

beforeEach(function (): void {
    $this->kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当']);
    $this->owner = KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]);
    $this->otherKitchen = Kitchen::factory()->create();
    $this->actingAs($this->owner, 'kitchen');
});

describe('一覧', function (): void {
    it('品目を並び順の小さい順に、写真・品名・値段を見る画面へのリンクで出し、休みの品目に「休み中」の札を出す', function (): void {
        $later = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'unit_price' => 1200, 'sort_order' => 2]);
        $first = menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当', 'unit_price' => 750, 'sort_order' => 1, 'is_resting' => true]);

        $response = $this->get('/kitchen/menu')->assertStatus(200);
        $dom = menuTestDom((string) $response->getContent());

        $names = array_map(fn ($node): string => trim((string) $node->textContent), iterator_to_array($dom->querySelectorAll('.list .name')));
        expect($names)->toBe(['朴葉みそ弁当', '焼き鮭弁当']);

        // 酒類の断りは一覧から外した（ユーザーの決定 2026-12-05）
        $response->assertSee('おんたけ弁当')
            ->assertDontSee('酒類は出せません');

        // 行の写真・品名・値段は 1 つのリンクで、見る画面へ向く。読み上げは「{品名}を直す」（見える字は増やさない）
        $row = fn (MenuItem $item) => $dom->querySelector('li.menu-item[data-id="'.$item->id.'"] > a.menu-row');
        expect($row($first)?->getAttribute('href'))->toBe(route('kitchen.menu.show', ['menuItem' => $first->id]))
            ->and($row($later)?->getAttribute('href'))->toBe(route('kitchen.menu.show', ['menuItem' => $later->id]))
            ->and(trim((string) $row($first)?->querySelector('.name + .sr')?->textContent))->toBe('を直す')
            ->and(trim((string) $row($later)?->querySelector('.menu-item__price')?->textContent))->toBe('1,200円')
            // 休みの品目だけ、値段の横に札を出し、行に休みの印を付ける（写真を薄く白黒にする・D-54）
            ->and(trim((string) $row($first)?->querySelector('.menu-item__price .menu-tag')?->textContent))->toBe('休み中')
            ->and($row($later)?->querySelector('.menu-tag'))->toBeNull()
            ->and($row($first)?->parentElement?->getAttribute('class'))->toBe('menu-item menu-item--resting')
            ->and($row($later)?->parentElement?->getAttribute('class'))->toBe('menu-item')
            ->and($dom->querySelector('a[href="'.route('kitchen.menu.create').'"]'))->not->toBeNull();
    });
});

describe('足す', function (): void {
    it('品目を文脈の店に作り、監査を 1 行書いて一覧へ戻す', function (): void {
        // 日替わりの枠の印（is_daily）を送られても受けず、枠にしない（監査にも書かない・D-53）
        $this->post('/kitchen/menu', menuTestInput(['name' => '  唐揚げ弁当　', 'is_daily' => '1']))
            ->assertRedirect(route('kitchen.menu'));

        $item = menuTestItems()->sole();
        expect($item->kitchen_id)->toBe($this->kitchen->id)
            ->and($item->name)->toBe('唐揚げ弁当')
            ->and($item->unit_price)->toBe(650)
            ->and($item->tax_category)->toBe(TaxCategory::Reduced)
            // 品目が無い店では 1 番目（いちばん下に足す形は MenuOrderTest で見る）
            ->and($item->sort_order)->toBe(1)
            ->and($item->is_daily)->toBeFalse()
            ->and($item->is_resting)->toBeFalse();

        // 上限を送らなければ上限なし（前の版の画面から足したとき）
        expect($item->daily_limit)->toBeNull();

        $log = menuTestAudit('menu_item.created', $this->owner, $item);
        // JSON の列はキーの並びを変えるので、並びは見ない
        expect($log->metadata)->toEqual(['detail' => ['unitPrice' => 650, 'taxCategory' => 'REDUCED', 'sortOrder' => 1, 'dailyLimit' => null]]);
    });

    it('上限を入れて足すと保存し、監査の dailyLimit に書く', function (): void {
        $this->post('/kitchen/menu', menuTestInput(['daily_limit' => '20']))
            ->assertRedirect(route('kitchen.menu'));

        $item = menuTestItems()->sole();
        expect($item->daily_limit)->toBe(20)
            ->and(menuTestAudit('menu_item.created', $this->owner, $item)->metadata)->toEqual(['detail' => ['unitPrice' => 650, 'taxCategory' => 'REDUCED', 'sortOrder' => 1, 'dailyLimit' => 20]]);
    });

    it('税の区分を送られても受けず、飲食料品にする（:dataset）', function (mixed $category): void {
        // 前の版の画面（欄が残っている）から送られたときも、断らずに飲食料品にする（D-56）
        $this->post('/kitchen/menu', menuTestInput(['tax_category' => $category]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu'));

        $item = menuTestItems()->sole();
        expect($item->tax_category)->toBe(TaxCategory::Reduced)
            ->and(menuTestAudit('menu_item.created', $this->owner, $item)->metadata)->toEqual(['detail' => ['unitPrice' => 650, 'taxCategory' => 'REDUCED', 'sortOrder' => 1, 'dailyLimit' => null]]);
    })->with([
        'STANDARD' => ['STANDARD'],
    ]);

    it('全角の数字と桁の区切りの値段を受ける', function (): void {
        $this->post('/kitchen/menu', menuTestInput(['unit_price' => '１，２００']))
            ->assertRedirect(route('kitchen.menu'));

        expect(menuTestItems()->sole()->unit_price)->toBe(1200);
    });

    it('境目の値（値段 100,000）は通す', function (array $input): void {
        $this->post('/kitchen/menu', menuTestInput($input))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu'));

        expect(menuTestItems()->count())->toBe(1);
    })->with([
        '値段 100,000' => [['unit_price' => '100000']],
    ]);

    it('送られた店の id は使わず、文脈の店に作る', function (): void {
        $this->post('/kitchen/menu', menuTestInput(['kitchen_id' => (string) $this->otherKitchen->id]))
            ->assertRedirect(route('kitchen.menu'));

        expect(menuTestItems()->sole()->kitchen_id)->toBe($this->kitchen->id);
    });
});

describe('入力の断り', function (): void {
    it(':dataset は断り、品目も監査も作らない', function (array $input, string $field, string $message): void {
        $this->from('/kitchen/menu/create')
            ->post('/kitchen/menu', menuTestInput($input))
            ->assertRedirect('/kitchen/menu/create')
            ->assertSessionHasErrors([$field => $message]);

        // 画面に出るのは 1 番目の文
        expect(session('errors')->first($field))->toBe($message)
            ->and(menuTestItems()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '品名が空' => [['name' => ''], 'name', '品名を入れてください'],
        '値段が 100,001' => [['unit_price' => '100001'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
    ]);
});

describe('直す', function (): void {
    it('見る画面は品名と値段と上限を表で見せ、「編集する」で編集する画面へ、消す口は「ほかの操作」に出す', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'unit_price' => 1200]);
        $item->forceFill(['daily_limit' => 20])->save();

        $dom = menuTestDom((string) $this->get(route('kitchen.menu.show', ['menuItem' => $item->id]))->assertStatus(200)->getContent());
        // 行の左に名前、右に値
        $rows = array_map(fn ($node): array => [trim((string) $node->firstElementChild?->textContent), trim((string) $node->lastElementChild?->textContent)], iterator_to_array($dom->querySelectorAll('ul.list > li')));

        // 次のお弁当の日が無い店（始める前）なので、上限の下にいまの数は出さない
        expect($rows)->toBe([['品名', '焼き鮭弁当'], ['値段', '1,200 円'], ['1 日の上限', '20 食まで']])
            // 見る画面に入力の欄は置かない（品名と値段は編集する画面で直す）
            ->and($dom->querySelector('#f-name'))->toBeNull()
            ->and(trim((string) $dom->querySelector('a.btn[href="'.route('kitchen.menu.edit', ['menuItem' => $item->id]).'"]')?->textContent))->toBe('焼き鮭弁当を編集する')
            // 消すの form は直すと同じ URL に DELETE で送る
            ->and($dom->querySelector('details.menu-more input[name="_method"][value="DELETE"]')?->closest('form')?->getAttribute('action'))->toBe(route('kitchen.menu.destroy', ['menuItem' => $item->id]));
    });

    it('編集する画面はいまの品名と値段と上限だけを出して PUT で送り、「やめる」と道の品名は見る画面へ向く', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'unit_price' => 700, 'tax_category' => TaxCategory::Standard, 'sort_order' => 3]);
        $item->forceFill(['daily_limit' => 0])->save();

        $dom = menuTestDom((string) $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(200)->getContent());
        $form = route('kitchen.menu.update', ['menuItem' => $item->id]);
        $show = route('kitchen.menu.show', ['menuItem' => $item->id]);

        expect($dom->querySelector('form[action="'.$form.'"] input[name="_method"]')?->getAttribute('value'))->toBe('PUT')
            ->and($dom->querySelector('#f-name')?->getAttribute('value'))->toBe('焼き鮭弁当')
            ->and($dom->querySelector('#f-unit_price')?->getAttribute('value'))->toBe('700')
            // 上限は 0〜MAX の数と「上限なし」（空）の radio。いまの値（0）を選んでおく
            ->and(array_map(fn ($node): string => (string) $node->getAttribute('value'), iterator_to_array($dom->querySelectorAll('input[type="radio"][name="daily_limit"]'))))
            ->toBe([...array_map(strval(...), range(0, DailyLimit::MAX)), ''])
            ->and(array_map(fn ($node): string => (string) $node->getAttribute('value'), iterator_to_array($dom->querySelectorAll('input[name="daily_limit"][checked]'))))->toBe(['0'])
            ->and(trim((string) $dom->querySelector('.limit__value')?->textContent))->toBe('売り切れ（0 食）')
            // 並び順の欄は置かない（一覧で動かして決める・ユーザーの決定 2026-12-06）
            ->and($dom->querySelector('#f-sort_order'))->toBeNull()
            // 税の区分の欄も置かない（飲食料品でないものの品目でも出さない・D-56）
            ->and($dom->querySelector('[name="tax_category"]'))->toBeNull()
            ->and((string) $dom->documentElement?->textContent)->not->toContain('税の区分')
            // 写真・出す／休み・消す口は見る画面に置く（ここには置かない）
            ->and($dom->querySelector('[name="photo"]'))->toBeNull()
            ->and($dom->querySelector('[name="serve"]'))->toBeNull()
            ->and($dom->querySelector('details.menu-more'))->toBeNull()
            // 道はメニュー › 品名 › 編集（上の 2 つは押すと戻る・今の画面は押せない・D-117）
            ->and(array_map(fn ($node): array => [trim((string) $node->textContent), (string) $node->getAttribute('href')], iterator_to_array($dom->querySelectorAll('.crumbs a'))))
            ->toBe([['メニュー', route('kitchen.menu')], ['焼き鮭弁当', $show]])
            ->and(trim((string) $dom->querySelector('.crumbs [aria-current="page"]')?->textContent))->toBe('編集')
            ->and(trim((string) $dom->querySelector('a.btn[href="'.$show.'"]')?->textContent))->toBe('やめる');
    });

    it('品目を書き換え、変えた列を監査に書いて、見る画面へ戻して「保存しました」を出す', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'unit_price' => 650, 'sort_order' => 1]);
        $show = route('kitchen.menu.show', ['menuItem' => $item->id]);

        $this->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput(['unit_price' => '680']))
            ->assertRedirect($show);

        expect($item->refresh()->unit_price)->toBe(680)
            ->and($item->name)->toBe('唐揚げ弁当');

        expect(menuTestAudit('menu_item.updated', $this->owner, $item)->metadata)->toBe(['detail' => ['changed' => ['unit_price']]]);

        $dom = menuTestDom((string) $this->get($show)->assertStatus(200)->getContent());
        expect(trim((string) $dom->querySelector('.toast > .grow')?->textContent))->toBe('保存しました');
    });

    it('断ったときは編集する画面へ戻し、打った値を残す。品目も監査も変えない', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'unit_price' => 650]);
        $edit = route('kitchen.menu.edit', ['menuItem' => $item->id]);

        $this->from($edit)
            ->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput(['name' => '焼き鮭弁当', 'unit_price' => '100001']))
            ->assertRedirect($edit)
            ->assertSessionHasErrors(['unit_price' => '値段は 0〜100,000 円の整数で入れてください']);

        expect($item->refresh()->unit_price)->toBe(650)
            ->and(AuditLog::query()->count())->toBe(0);

        $dom = menuTestDom((string) $this->get($edit)->assertStatus(200)->getContent());
        expect($dom->querySelector('#f-name')?->getAttribute('value'))->toBe('焼き鮭弁当')
            ->and($dom->querySelector('#f-unit_price')?->getAttribute('value'))->toBe('100001');
    });

    it('税の区分は送られても受けず、今の区分を保つ（:dataset）', function (TaxCategory $current, ?string $sent): void {
        // 前に飲食料品でないものにした品目を、黙って飲食料品にしない（D-56）
        $item = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'unit_price' => 700, 'tax_category' => $current]);
        $input = menuTestInput(['name' => '焼き鮭弁当', 'unit_price' => '720']);
        if ($sent !== null) {
            $input['tax_category'] = $sent;
        }

        $this->put(route('kitchen.menu.update', ['menuItem' => $item->id]), $input)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu.show', ['menuItem' => $item->id]));

        expect($item->refresh()->tax_category)->toBe($current)
            ->and($item->unit_price)->toBe(720)
            ->and(menuTestAudit('menu_item.updated', $this->owner, $item)->metadata)->toBe(['detail' => ['changed' => ['unit_price']]]);
    })->with([
        'STANDARD の品目・REDUCED を送る' => [TaxCategory::Standard, 'REDUCED'],
    ]);
});

describe('1 日の上限', function (): void {
    it('編集で上限を :dataset、監査の changed に daily_limit を書いて見る画面へ戻す', function (string $sent, ?int $saved): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'unit_price' => 650]);
        $item->forceFill(['daily_limit' => 5])->save();

        $this->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput(['daily_limit' => $sent]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu.show', ['menuItem' => $item->id]));

        expect($item->refresh()->daily_limit)->toBe($saved)
            ->and(menuTestAudit('menu_item.updated', $this->owner, $item)->metadata)->toBe(['detail' => ['changed' => ['daily_limit']]]);
    })->with([
        '入れる（全角の数字も受ける）' => ['２０', 20],
        '空で上限なし' => ['', null],
        '0 で売り切れ' => ['0', 0],
    ]);

    it('上限が :dataset なら断り、上限も監査も変えない', function (string $sent): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'unit_price' => 650]);
        $item->forceFill(['daily_limit' => 5])->save();
        $edit = route('kitchen.menu.edit', ['menuItem' => $item->id]);

        $this->from($edit)
            ->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput(['daily_limit' => $sent]))
            ->assertRedirect($edit)
            ->assertSessionHasErrors(['daily_limit' => '上限は 0〜'.DailyLimit::MAX.' の整数で選んでください']);

        expect($item->refresh()->daily_limit)->toBe(5)
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        'MAX＋1（上の外）' => [(string) (DailyLimit::MAX + 1)],
        '小数' => ['1.5'],
    ]);

    it('daily_limit を送らない直し（前の版の画面から）は、上限を変えない', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'unit_price' => 650]);
        $item->forceFill(['daily_limit' => 5])->save();

        $this->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput(['unit_price' => '680']))
            ->assertRedirect(route('kitchen.menu.show', ['menuItem' => $item->id]));

        expect($item->refresh()->daily_limit)->toBe(5)
            ->and($item->unit_price)->toBe(680)
            ->and(menuTestAudit('menu_item.updated', $this->owner, $item)->metadata)->toBe(['detail' => ['changed' => ['unit_price']]]);
    });

    it('一覧の行の値段の下に「上限 N 食」か「上限なし」を出す', function (): void {
        $limited = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'sort_order' => 1]);
        $limited->forceFill(['daily_limit' => 20])->save();
        menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当', 'sort_order' => 2]);

        $dom = menuTestDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());

        expect(array_map(fn ($node): string => trim((string) $node->textContent), iterator_to_array($dom->querySelectorAll('.menu-item__price + .meta'))))
            ->toBe(['上限 20 食', '上限なし']);
    });
});

describe('消す', function (): void {
    it('soft delete にし、監査を書き、一覧から外す', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当']);

        $this->delete(route('kitchen.menu.destroy', ['menuItem' => $item->id]))
            ->assertRedirect(route('kitchen.menu'));

        // 行は残る（soft delete）
        expect(menuTestItems()->findOrFail($item->id)->deleted_at)->not->toBeNull();

        expect(menuTestAudit('menu_item.deleted', $this->owner, $item)->metadata)->toBeNull();

        $this->get('/kitchen/menu')->assertStatus(200)->assertDontSee('朴葉みそ弁当');
        $this->get(route('kitchen.menu.show', ['menuItem' => $item->id]))->assertStatus(404);
        $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(404);
        $this->delete(route('kitchen.menu.destroy', ['menuItem' => $item->id]))->assertStatus(404);
        expect(AuditLog::query()->count())->toBe(1);
    });
});

describe('出す／休み', function (): void {
    it('休みにし、監査を書き、知らせと前に戻す「取り消す」を出す', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当']);

        $this->post(route('kitchen.menu.rest', ['menuItem' => $item->id]), ['serve' => '0'])
            ->assertRedirect(route('kitchen.menu.show', ['menuItem' => $item->id]))
            ->assertSessionHas('notice', [
                'for' => 'menu-serve-'.$item->id,
                'text' => '朴葉みそ弁当を休みにしました',
                'undo' => route('kitchen.menu.rest', ['menuItem' => $item->id, 'serve' => 1]),
                'tone' => 'quiet',
            ]);

        expect($item->refresh()->is_resting)->toBeTrue();

        menuTestAudit('menu_item.rested', $this->owner, $item);

        // 戻った見る画面に知らせが出る
        $dom = menuTestDom((string) $this->get(route('kitchen.menu.show', ['menuItem' => $item->id]))->assertStatus(200)->getContent());
        expect(trim((string) $dom->querySelector('.toast > .grow')?->textContent))->toBe('朴葉みそ弁当を休みにしました')
            ->and($dom->querySelector('input[type="checkbox"][name="serve"]')?->hasAttribute('checked'))->toBeFalse()
            ->and($dom->querySelector('.toast form')?->getAttribute('action'))->toBe(route('kitchen.menu.rest', ['menuItem' => $item->id, 'serve' => 1]));
    });

    it('「取り消す」（URL の serve=1）で出す形に戻す', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当', 'is_resting' => true]);

        $this->post(route('kitchen.menu.rest', ['menuItem' => $item->id, 'serve' => 1]))
            ->assertRedirect(route('kitchen.menu.show', ['menuItem' => $item->id]))
            ->assertSessionHas('notice.text', '朴葉みそ弁当を出しました')
            ->assertSessionHas('notice.tone', 'ok');

        expect($item->refresh()->is_resting)->toBeFalse()
            ->and(AuditLog::query()->sole()->action)->toBe('menu_item.resumed');
    });

    it('serve が 0 か 1 でなければ断る', function (mixed $serve): void {
        $item = menuTestItem($this->kitchen);

        $this->from(route('kitchen.menu.show', ['menuItem' => $item->id]))
            ->post(route('kitchen.menu.rest', ['menuItem' => $item->id]), $serve === null ? [] : ['serve' => $serve])
            ->assertRedirect(route('kitchen.menu.show', ['menuItem' => $item->id]))
            ->assertSessionHasErrors('serve');

        expect($item->refresh()->is_resting)->toBeFalse()
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '2' => ['2'],
    ]);
});
