<?php

declare(strict_types=1);

use App\Domain\Audit\ActorType;
use App\Domain\Kitchen\ApprovedVia;
use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Menu\TaxCategory;
use App\Models\AuditLog;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\MenuItemImage;
use App\Models\Scopes\KitchenScope;
use App\Support\StateWrites;
use Dom\HTMLDocument;
use Dom\Node;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| メニューの品目（設計書 §6-2 K-5・Q-43・§13-2）を、オーナーの組の HTTP で確かめる。
| 店 A のオーナーでログインする。店 B の品目には触れない（404）ことも見る。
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
    it('品目を並び順の小さい順に、写真・品名・値段を直す画面へのリンクで出し、休みの品目に「休み中」の札を出す', function (): void {
        $later = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'unit_price' => 1200, 'sort_order' => 2]);
        $first = menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当', 'unit_price' => 750, 'sort_order' => 1, 'is_resting' => true]);

        $response = $this->get('/kitchen/menu')->assertStatus(200);
        $dom = menuTestDom((string) $response->getContent());

        $names = array_map(fn ($node): string => trim((string) $node->textContent), iterator_to_array($dom->querySelectorAll('.list .name')));
        expect($names)->toBe(['朴葉みそ弁当', '焼き鮭弁当']);

        // 酒類の断りは一覧から外した（ユーザーの決定 2026-12-05）
        $response->assertSee('おんたけ弁当')
            ->assertDontSee('酒類は出せません');

        // 行の写真・品名・値段は 1 つのリンクで、直す画面へ向く。読み上げは「{品名}を直す」（見える字は増やさない）
        $row = fn (MenuItem $item) => $dom->querySelector('li.menu-item[data-id="'.$item->id.'"] > a.menu-row');
        expect($row($first)?->getAttribute('href'))->toBe(route('kitchen.menu.edit', ['menuItem' => $first->id]))
            ->and($row($later)?->getAttribute('href'))->toBe(route('kitchen.menu.edit', ['menuItem' => $later->id]))
            ->and(trim((string) $row($first)?->querySelector('.name + .sr')?->textContent))->toBe('を直す')
            ->and(trim((string) $row($later)?->querySelector('.menu-item__price')?->textContent))->toBe('1,200円')
            // 休みの品目だけ、値段の横に札を出し、行に休みの印を付ける（写真を薄く白黒にする・D-54）
            ->and(trim((string) $row($first)?->querySelector('.menu-item__price .menu-tag')?->textContent))->toBe('休み中')
            ->and($row($later)?->querySelector('.menu-tag'))->toBeNull()
            ->and($row($first)?->parentElement?->getAttribute('class'))->toBe('menu-item menu-item--resting')
            ->and($row($later)?->parentElement?->getAttribute('class'))->toBe('menu-item')
            ->and($dom->querySelector('a[href="'.route('kitchen.menu.create').'"]'))->not->toBeNull();
    });

    it('一覧に出す／休みの切り替え・「直す」のボタン・写真の画面への口を置かない（D-60）', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当']);
        menuTestItem($this->kitchen, ['name' => '焼き鮭弁当']);

        $response = $this->get('/kitchen/menu')->assertStatus(200);
        $dom = menuTestDom((string) $response->getContent());

        expect($dom->querySelector('form[action="'.route('kitchen.menu.rest', ['menuItem' => $item->id]).'"]'))->toBeNull()
            ->and($dom->querySelector('.toggle'))->toBeNull()
            ->and($dom->querySelector('a[href="'.route('kitchen.menu.photo', ['menuItem' => $item->id]).'"]'))->toBeNull()
            ->and($dom->querySelector('.menu-edit'))->toBeNull();
        $response->assertDontSee('写真を入れる');

        // 行の中は、直す画面へのリンクと取っ手の 2 つだけ。行のリンクは 1 本だけ（「直す」のボタンを別に置かない）
        $row = $dom->querySelector('li.menu-item[data-id="'.$item->id.'"]');
        $children = iterator_to_array($row?->children ?? []);
        expect(array_map(fn ($node): string => (string) $node->getAttribute('class'), $children))->toBe(['menu-row', 'menu-grip'])
            ->and($row?->querySelectorAll('a')->length)->toBe(1);
    });

    it('品目が無いときは、弁当を足す口だけを出す', function (): void {
        $response = $this->get('/kitchen/menu')->assertStatus(200);
        $dom = menuTestDom((string) $response->getContent());

        $response->assertSee('まず、売る弁当を', false)->assertDontSee('酒類は出せません');
        expect($dom->querySelector('.list'))->toBeNull()
            ->and($dom->querySelector('a.btn--fill[href="'.route('kitchen.menu.create').'"]'))->not->toBeNull();
    });

    it('写真のある品目は写真を、無い品目は同じ大きさの無地の四角に食器の印を出す（字は出さない）', function (): void {
        $withPhoto = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'sort_order' => 1]);
        $withoutPhoto = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'sort_order' => 2]);
        $image = MenuItemImage::factory()->forItem($withPhoto)->create();

        $dom = menuTestDom((string) $this->get('/kitchen/menu')->assertStatus(200)->getContent());
        $row = fn (MenuItem $item) => $dom->querySelector('li.menu-item[data-id="'.$item->id.'"] > a.menu-row');
        $none = $row($withoutPhoto)?->querySelector('.menu-thumb--none');

        expect($row($withPhoto)?->querySelector('img.menu-thumb')?->getAttribute('src'))->toBe(route('public.photo', ['token' => $image->public_key]))
            // 品名がリンクの名前になるので、写真は飾り（alt は空）
            ->and($row($withPhoto)?->querySelector('img.menu-thumb')?->getAttribute('alt'))->toBe('')
            ->and($row($withoutPhoto)?->querySelector('img'))->toBeNull()
            ->and($none?->getAttribute('aria-hidden'))->toBe('true')
            ->and($none?->querySelector('svg use')?->getAttribute('href'))->toBe('#i-menu')
            ->and(trim((string) $none?->textContent))->toBe('');
    });

    it('止めた写真と、写真を配らない店（止めた店）の写真は出さず、無地の四角を出す', function (Closure $setup): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当']);
        $image = MenuItemImage::factory()->forItem($item)->create();
        $setup($this->kitchen, $image);

        $response = $this->get('/kitchen/menu')->assertStatus(200);
        $dom = menuTestDom((string) $response->getContent());

        expect($dom->querySelector('a.menu-row img'))->toBeNull()
            ->and($dom->querySelector('a.menu-row .menu-thumb--none'))->not->toBeNull();
        $response->assertDontSee($image->public_key);
    })->with([
        '止めた写真' => [function (Kitchen $kitchen, MenuItemImage $image): void {
            $image->forceFill(['disabled_at' => now()])->save();
        }],
        '止めた店' => [function (Kitchen $kitchen): void {
            StateWrites::run(fn () => $kitchen->forceFill(['status' => KitchenStatus::Suspended, 'approved_via' => ApprovedVia::Auto, 'suspended_at' => now()])->save());
        }],
    ]);

    it('弁当を足す・直す画面にも酒類の断りを出さない', function (): void {
        $item = menuTestItem($this->kitchen);

        $this->get(route('kitchen.menu.create'))->assertStatus(200)->assertDontSee('酒類は出せません');
        $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(200)->assertDontSee('酒類は出せません');
    });

    it('ほかの店の品目と消した品目は出ない', function (): void {
        menuTestItem($this->kitchen, ['name' => '自分の店の弁当']);
        menuTestItem($this->otherKitchen, ['name' => 'よその店の弁当']);
        menuTestItem($this->kitchen, ['name' => '消した弁当'])->delete();

        $this->get('/kitchen/menu')->assertStatus(200)
            ->assertSee('自分の店の弁当')
            ->assertDontSee('よその店の弁当')
            ->assertDontSee('消した弁当');
    });

    it('ログインしていなければ、ログインへ戻す', function (): void {
        auth('kitchen')->logout();

        $this->get('/kitchen/menu')->assertRedirect('/kitchen/login');
    });
});

describe('足す', function (): void {
    it('足す画面は空の form を出し、税の区分の欄は出さない', function (): void {
        $response = $this->get('/kitchen/menu/create')->assertStatus(200);
        $dom = menuTestDom((string) $response->getContent());

        // 税の区分は飲食料品に固定する（D-56）
        expect($dom->querySelector('form[action="'.route('kitchen.menu.store').'"][method="POST"]'))->not->toBeNull()
            ->and($dom->querySelector('input[name="_method"]'))->toBeNull()
            ->and($dom->querySelector('[name="tax_category"]'))->toBeNull();
        $response->assertDontSee('税の区分');
    });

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

        $log = menuTestAudit('menu_item.created', $this->owner, $item);
        // JSON の列はキーの並びを変えるので、並びは見ない
        expect($log->metadata)->toEqual(['detail' => ['unitPrice' => 650, 'taxCategory' => 'REDUCED', 'sortOrder' => 1]]);
    });

    it('税の区分を送られても受けず、飲食料品にする（:dataset）', function (mixed $category): void {
        // 前の版の画面（欄が残っている）から送られたときも、断らずに飲食料品にする（D-56）
        $this->post('/kitchen/menu', menuTestInput(['tax_category' => $category]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu'));

        $item = menuTestItems()->sole();
        expect($item->tax_category)->toBe(TaxCategory::Reduced)
            ->and(menuTestAudit('menu_item.created', $this->owner, $item)->metadata)->toEqual(['detail' => ['unitPrice' => 650, 'taxCategory' => 'REDUCED', 'sortOrder' => 1]]);
    })->with([
        'STANDARD' => ['STANDARD'],
        'standard' => ['standard'],
        '無い値' => ['ALCOHOL'],
        '配列' => [['STANDARD']],
    ]);

    it('全角の数字と桁の区切りの値段を受ける', function (): void {
        $this->post('/kitchen/menu', menuTestInput(['unit_price' => '１，２００']))
            ->assertRedirect(route('kitchen.menu'));

        expect(menuTestItems()->sole()->unit_price)->toBe(1200);
    });

    it('境目の値（品名 50 字・値段 0 と 100,000）は通す', function (array $input): void {
        $this->post('/kitchen/menu', menuTestInput($input))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('kitchen.menu'));

        expect(menuTestItems()->count())->toBe(1);
    })->with([
        '品名 50 字' => [['name' => str_repeat('弁', 50)]],
        '値段 0' => [['unit_price' => '0']],
        '値段 100,000' => [['unit_price' => '100000']],
        '値段 100,000（区切りつき）' => [['unit_price' => '100,000']],
        '品名に絵文字の ZWJ' => [['name' => "家族\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}弁当"]],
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
        '品名が空白だけ' => [['name' => " 　\u{200B}"], 'name', '品名を入れてください'],
        '品名が 51 字' => [['name' => str_repeat('弁', 51)], 'name', '品名は 50 字までにしてください'],
        '品名に改行' => [['name' => "唐揚げ\n弁当"], 'name', '品名に使えない字が入っています'],
        '品名にタブ' => [['name' => "唐揚げ\t弁当"], 'name', '品名に使えない字が入っています'],
        '品名に行の区切り（U+2028）' => [['name' => "唐揚げ\u{2028}弁当"], 'name', '品名に使えない字が入っています'],
        '品名に段落の区切り（U+2029）' => [['name' => "唐揚げ\u{2029}弁当"], 'name', '品名に使えない字が入っています'],
        '品名に向きの上書き（U+202E）' => [['name' => "唐揚げ\u{202E}弁当"], 'name', '品名に使えない字が入っています'],
        '品名に向きの分離（U+2066）' => [['name' => "唐揚げ\u{2066}弁当"], 'name', '品名に使えない字が入っています'],
        '品名が配列' => [['name' => ['唐揚げ']], 'name', '品名を入れてください'],
        '値段が空' => [['unit_price' => ''], 'unit_price', '値段を入れてください'],
        '値段が漢数字' => [['unit_price' => '六百五十'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段が負' => [['unit_price' => '-1'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段に小数' => [['unit_price' => '650.5'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段が 100,001' => [['unit_price' => '100001'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段が 1,000,000' => [['unit_price' => '1,000,000'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段が配列' => [['unit_price' => ['650']], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段の区切りが 3 桁ごとでない（1,2,3）' => [['unit_price' => '1,2,3'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段の区切りが 3 桁ごとでない（12,00）' => [['unit_price' => '12,00'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段の頭が区切り' => [['unit_price' => ',650'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
        '値段の頭が 0 の区切り（0,650）' => [['unit_price' => '0,650'], 'unit_price', '値段は 0〜100,000 円の整数で入れてください'],
    ]);

    it('直すときも同じく断り、品目を変えない', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'unit_price' => 650]);
        $edit = route('kitchen.menu.edit', ['menuItem' => $item->id]);

        $this->from($edit)
            ->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput(['unit_price' => '六百五十']))
            ->assertRedirect($edit)
            ->assertSessionHasErrors(['unit_price' => '値段は 0〜100,000 円の整数で入れてください']);

        expect($item->refresh()->unit_price)->toBe(650)
            ->and(AuditLog::query()->count())->toBe(0);

        // 戻った画面に誤りの文と前の入力が出る（テストの要求はクッキーを持ち越さないので、セッションの id を渡す）
        $dom = menuTestDom((string) $this->withCookie((string) config('session.cookie'), session()->getId())
            ->get($edit)
            ->assertStatus(200)
            ->getContent());
        expect(trim((string) $dom->querySelector('#f-unit_price-err')?->textContent))->toBe('＊値段は 0〜100,000 円の整数で入れてください')
            ->and($dom->querySelector('#f-unit_price')?->getAttribute('value'))->toBe('六百五十');
    });
});

describe('直す', function (): void {
    it('直す画面はいまの値を出し、PUT で送る', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'unit_price' => 700, 'tax_category' => TaxCategory::Standard, 'sort_order' => 3]);

        $dom = menuTestDom((string) $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(200)->getContent());
        $form = route('kitchen.menu.update', ['menuItem' => $item->id]);

        expect($dom->querySelector('form[action="'.$form.'"] input[name="_method"]')?->getAttribute('value'))->toBe('PUT')
            ->and($dom->querySelector('#f-name')?->getAttribute('value'))->toBe('焼き鮭弁当')
            ->and($dom->querySelector('#f-unit_price')?->getAttribute('value'))->toBe('700')
            // 並び順の欄は置かない（一覧で動かして決める・ユーザーの決定 2026-12-06）
            ->and($dom->querySelector('#f-sort_order'))->toBeNull()
            // 税の区分の欄も置かない（飲食料品でないものの品目でも出さない・D-56）
            ->and($dom->querySelector('[name="tax_category"]'))->toBeNull()
            ->and((string) $dom->documentElement?->textContent)->not->toContain('税の区分')
            // 消すの form は直すと同じ URL に DELETE で送る
            ->and($dom->querySelector('input[name="_method"][value="DELETE"]')?->closest('form')?->getAttribute('action'))->toBe(route('kitchen.menu.destroy', ['menuItem' => $item->id]));
    });

    it('写真をいちばん上（保存の form より前）に出し、消す口は「ほかの操作」の中にしまう', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当']);
        $image = MenuItemImage::factory()->forItem($item)->create();

        $dom = menuTestDom((string) $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(200)->getContent());
        // 写真の枠は、写真を送る form の中の label（押すとすぐ写真を選ぶ・ユーザーの決定 2026-12-07）
        $photoLink = $dom->querySelector('form[action="'.route('kitchen.menu.photo.store', ['menuItem' => $item->id]).'"] label.menu-pic--lg');
        $saveForm = $dom->querySelector('form[action="'.route('kitchen.menu.update', ['menuItem' => $item->id]).'"]');
        $deleteForm = $dom->querySelector('input[name="_method"][value="DELETE"]')?->closest('form');

        expect($photoLink?->querySelector('img.photo')?->getAttribute('src'))->toBe(route('public.photo', ['token' => $image->public_key]))
            // 写真の口は、保存の form より前にある
            ->and($saveForm)->not->toBeNull()
            ->and($photoLink !== null && $saveForm !== null && ($photoLink->compareDocumentPosition($saveForm) & Node::DOCUMENT_POSITION_FOLLOWING) !== 0)->toBeTrue()
            ->and($deleteForm?->closest('details.menu-more'))->not->toBeNull()
            ->and($dom->querySelector('details.menu-more')?->hasAttribute('open'))->toBeFalse()
            ->and(trim((string) $dom->querySelector('details.menu-more > summary')?->textContent))->toBe('ほかの操作');
    });

    it('写真が無いとき・止めた写真のときは、いちばん上に写真の無い枠を出す', function (bool $disabledPhoto): void {
        $item = menuTestItem($this->kitchen);
        $image = $disabledPhoto ? MenuItemImage::factory()->forItem($item)->create(['disabled_at' => now()]) : null;

        $response = $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(200);
        $dom = menuTestDom((string) $response->getContent());

        // 止めた写真は替える物があるので「写真を替える」（替えても止めたまま・K-7）
        expect($dom->querySelector('label.menu-pic--lg img'))->toBeNull()
            ->and(trim((string) $dom->querySelector('label.menu-pic--lg .menu-pic__empty')?->textContent))->toBe($disabledPhoto ? '写真を替える' : '写真を入れる');
        if ($image !== null) {
            $response->assertDontSee($image->public_key);
        }
    })->with(['写真が無い' => [false], '止めた写真' => [true]]);

    it('保存の form の下（「ほかの操作」より前）に出す／休みの切り替えを出す', function (bool $resting): void {
        $item = menuTestItem($this->kitchen, ['name' => '焼き鮭弁当', 'is_resting' => $resting]);

        $dom = menuTestDom((string) $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(200)->getContent());
        $toggle = $dom->querySelector('form[action="'.route('kitchen.menu.rest', ['menuItem' => $item->id]).'"]');
        $checkbox = $toggle?->querySelector('input[type="checkbox"][name="serve"]');
        $saveForm = $dom->querySelector('form[action="'.route('kitchen.menu.update', ['menuItem' => $item->id]).'"]');
        $more = $dom->querySelector('details.menu-more');
        $follows = fn (?Node $a, ?Node $b): bool => $a !== null && $b !== null && ($a->compareDocumentPosition($b) & Node::DOCUMENT_POSITION_FOLLOWING) !== 0;

        expect($checkbox?->getAttribute('aria-label'))->toBe('焼き鮭弁当を出す')
            ->and($checkbox?->hasAttribute('checked'))->toBe(! $resting)
            // 書きかけの品名と値段を、切り替えで黙って捨てないように、保存の form の下に置く
            ->and($follows($saveForm, $toggle))->toBeTrue()
            ->and($follows($toggle, $more))->toBeTrue()
            ->and($toggle?->closest('details'))->toBeNull();
    })->with(['出している' => [false], '休み' => [true]]);

    it('値段の ⓘ に配送料を含めた税込の値段を出す', function (): void {
        $dom = menuTestDom((string) $this->get(route('kitchen.menu.create'))->assertStatus(200)->getContent());
        $tip = $dom->querySelector('#f-unit_price')?->closest('.field')?->querySelector('details.tip');

        expect(trim((string) $tip?->querySelector('.tip-box')?->textContent))->toBe('配送料を含めた値段（税込）を入れてください')
            ->and(trim((string) $tip?->querySelector('summary .sr')?->textContent))->toBe('値段のこと')
            // 足す画面には、まだ出す／休みも消す口も無い。写真の枠は保存の form の中（写真を送るだけの form は無い）
            ->and($dom->querySelector('form[action="'.route('kitchen.menu.store').'"] label.menu-pic--lg'))->not->toBeNull()
            ->and($dom->querySelectorAll('form[enctype="multipart/form-data"]'))->toHaveCount(1)
            ->and($dom->querySelector('.toggle'))->toBeNull()
            ->and($dom->querySelector('details.menu-more'))->toBeNull();
    });

    it('品目を書き換え、変えた列を監査に書いて一覧へ戻す', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'unit_price' => 650, 'sort_order' => 1]);

        $this->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput(['unit_price' => '680']))
            ->assertRedirect(route('kitchen.menu'));

        expect($item->refresh()->unit_price)->toBe(680)
            ->and($item->name)->toBe('唐揚げ弁当');

        expect(menuTestAudit('menu_item.updated', $this->owner, $item)->metadata)->toBe(['detail' => ['changed' => ['unit_price']]]);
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
            ->assertRedirect(route('kitchen.menu'));

        expect($item->refresh()->tax_category)->toBe($current)
            ->and($item->unit_price)->toBe(720)
            ->and(menuTestAudit('menu_item.updated', $this->owner, $item)->metadata)->toBe(['detail' => ['changed' => ['unit_price']]]);
    })->with([
        'STANDARD の品目・送らない' => [TaxCategory::Standard, null],
        'STANDARD の品目・REDUCED を送る' => [TaxCategory::Standard, 'REDUCED'],
        'REDUCED の品目・STANDARD を送る' => [TaxCategory::Reduced, 'STANDARD'],
        'REDUCED の品目・無い値を送る' => [TaxCategory::Reduced, 'ALCOHOL'],
    ]);

    it('何も変えずに送り直しても、監査を書かない', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '唐揚げ弁当', 'unit_price' => 650, 'sort_order' => 1]);

        $this->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput())
            ->assertRedirect(route('kitchen.menu'));

        expect(AuditLog::query()->count())->toBe(0);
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
        $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(404);
        $this->delete(route('kitchen.menu.destroy', ['menuItem' => $item->id]))->assertStatus(404);
        expect(AuditLog::query()->count())->toBe(1);
    });
});

describe('出す／休み', function (): void {
    it('休みにし、監査を書き、知らせと前に戻す「取り消す」を出す', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当']);

        $this->post(route('kitchen.menu.rest', ['menuItem' => $item->id]), ['serve' => '0'])
            ->assertRedirect(route('kitchen.menu.edit', ['menuItem' => $item->id]))
            ->assertSessionHas('notice', [
                'for' => 'menu-serve-'.$item->id,
                'text' => '朴葉みそ弁当を休みにしました',
                'undo' => route('kitchen.menu.rest', ['menuItem' => $item->id, 'serve' => 1]),
                'tone' => 'quiet',
            ]);

        expect($item->refresh()->is_resting)->toBeTrue();

        menuTestAudit('menu_item.rested', $this->owner, $item);

        // 戻った直す画面の、切り替えの下に知らせが出る
        $dom = menuTestDom((string) $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(200)->getContent());
        expect(trim((string) $dom->querySelector('form[action="'.route('kitchen.menu.rest', ['menuItem' => $item->id]).'"] + .notice .grow')?->textContent))->toBe('朴葉みそ弁当を休みにしました')
            ->and($dom->querySelector('input[type="checkbox"][name="serve"]')?->hasAttribute('checked'))->toBeFalse()
            ->and($dom->querySelector('.notice form')?->getAttribute('action'))->toBe(route('kitchen.menu.rest', ['menuItem' => $item->id, 'serve' => 1]));
    });

    it('「取り消す」（URL の serve=1）で出す形に戻す', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当', 'is_resting' => true]);

        $this->post(route('kitchen.menu.rest', ['menuItem' => $item->id, 'serve' => 1]))
            ->assertRedirect(route('kitchen.menu.edit', ['menuItem' => $item->id]))
            ->assertSessionHas('notice.text', '朴葉みそ弁当を出しました')
            ->assertSessionHas('notice.tone', 'ok');

        expect($item->refresh()->is_resting)->toBeFalse()
            ->and(AuditLog::query()->sole()->action)->toBe('menu_item.resumed');
    });

    it('もう休みの品目を休みにしても、監査を増やさない', function (): void {
        $item = menuTestItem($this->kitchen);

        $this->post(route('kitchen.menu.rest', ['menuItem' => $item->id]), ['serve' => '0'])->assertRedirect(route('kitchen.menu.edit', ['menuItem' => $item->id]));
        $this->post(route('kitchen.menu.rest', ['menuItem' => $item->id]), ['serve' => '0'])->assertRedirect(route('kitchen.menu.edit', ['menuItem' => $item->id]));

        expect($item->refresh()->is_resting)->toBeTrue()
            ->and(AuditLog::query()->count())->toBe(1);
    });

    it('もうその形だった（古いタブ）ときは、知らせだけ出して「取り消す」を出さない', function (): void {
        $item = menuTestItem($this->kitchen, ['name' => '朴葉みそ弁当', 'is_resting' => true]);

        $this->post(route('kitchen.menu.rest', ['menuItem' => $item->id]), ['serve' => '0'])
            ->assertRedirect(route('kitchen.menu.edit', ['menuItem' => $item->id]))
            ->assertSessionHas('notice', [
                'for' => 'menu-serve-'.$item->id,
                'text' => '朴葉みそ弁当を休みにしました',
                'undo' => null,
                'tone' => 'quiet',
            ]);

        expect($item->refresh()->is_resting)->toBeTrue()
            ->and(AuditLog::query()->count())->toBe(0);

        // 知らせに「取り消す」の form が無い（押しても休みだった品目を出す形にしない）
        $dom = menuTestDom((string) $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertStatus(200)->getContent());
        expect(trim((string) $dom->querySelector('.notice .grow')?->textContent))->toBe('朴葉みそ弁当を休みにしました')
            ->and($dom->querySelector('.notice form'))->toBeNull();
    });

    it('serve が 0 か 1 でなければ断る', function (mixed $serve): void {
        $item = menuTestItem($this->kitchen);

        $this->from(route('kitchen.menu.edit', ['menuItem' => $item->id]))
            ->post(route('kitchen.menu.rest', ['menuItem' => $item->id]), $serve === null ? [] : ['serve' => $serve])
            ->assertRedirect(route('kitchen.menu.edit', ['menuItem' => $item->id]))
            ->assertSessionHasErrors('serve');

        expect($item->refresh()->is_resting)->toBeFalse()
            ->and(AuditLog::query()->count())->toBe(0);
    })->with([
        '無い' => [null],
        '2' => ['2'],
        'yes' => ['yes'],
        '配列' => [['1']],
    ]);
});

describe('ほかの店の品目', function (): void {
    it('直す画面・直す・消す・休みは 404 で、品目も監査も変えない', function (): void {
        $other = menuTestItem($this->otherKitchen, ['name' => 'よその店の弁当', 'unit_price' => 900]);

        $this->get(route('kitchen.menu.edit', ['menuItem' => $other->id]))->assertStatus(404)->assertDontSee('よその店の弁当');
        $this->put(route('kitchen.menu.update', ['menuItem' => $other->id]), menuTestInput(['unit_price' => '1']))->assertStatus(404);
        $this->post(route('kitchen.menu.rest', ['menuItem' => $other->id]), ['serve' => '0'])->assertStatus(404);
        $this->delete(route('kitchen.menu.destroy', ['menuItem' => $other->id]))->assertStatus(404);

        $other = menuTestItems()->findOrFail($other->id);
        expect($other->unit_price)->toBe(900)
            ->and($other->is_resting)->toBeFalse()
            ->and($other->deleted_at)->toBeNull()
            ->and(AuditLog::query()->count())->toBe(0);
    });
});

describe('CSRF', function (): void {
    it('token の無い POST・PUT・DELETE は 419 で、品目を変えない', function (): void {
        $item = menuTestItem($this->kitchen, ['unit_price' => 650]);
        // テストの間は Laravel が CSRF の検査を外すので、local にして効かせる
        $this->app['env'] = 'local';

        $this->post('/kitchen/menu', menuTestInput(['name' => '新しい弁当']))->assertStatus(419);
        $this->put(route('kitchen.menu.update', ['menuItem' => $item->id]), menuTestInput(['unit_price' => '1']))->assertStatus(419);
        $this->post(route('kitchen.menu.rest', ['menuItem' => $item->id]), ['serve' => '0'])->assertStatus(419);
        $this->delete(route('kitchen.menu.destroy', ['menuItem' => $item->id]))->assertStatus(419);

        $item->refresh();
        expect(menuTestItems()->count())->toBe(1)
            ->and($item->unit_price)->toBe(650)
            ->and($item->is_resting)->toBeFalse()
            ->and($item->deleted_at)->toBeNull()
            ->and(AuditLog::query()->count())->toBe(0);
    });
});
