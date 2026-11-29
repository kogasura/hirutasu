<?php

declare(strict_types=1);

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\View\ViewException;
use Tests\TestCase;

/*
| 画面の部品（resources/views/components）の形を、web の組の middleware を通した HTTP の返事で確かめる。
| 動き（押した瞬間に止める・2 回押させる）は public/js/app.js にあり、ブラウザで確かめる。
*/

/**
 * 部品を web の組の route で描く（セッション・CSRF・$errors が効く形）。
 */
function componentRoute(string $uri, string $template): void
{
    Route::middleware('web')->get($uri, fn (): string => Blade::render($template));
}

/**
 * 返事の HTML を DOM にする。
 */
function componentDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

/**
 * セレクタに当たる要素を 1 つ返す（無ければ落とす）。
 */
function componentElement(HTMLDocument $dom, string $selector): Element
{
    $element = $dom->querySelector($selector);
    expect($element)->toBeInstanceOf(Element::class, "{$selector} が無い");
    assert($element instanceof Element);

    return $element;
}

/**
 * 部品を web の組の route で描き、200 を確かめて DOM にする。
 *
 * @param  array<string, mixed>  $session
 */
function renderComponent(TestCase $test, string $template, array $session = []): HTMLDocument
{
    componentRoute('/__test/component', $template);

    return componentDom((string) $test->withSession($session)->get('/__test/component')->assertStatus(200)->getContent());
}

/**
 * 部品の form が POST で action と x-data=actionForm を持ち、CSRF の token が session の物と同じことを確かめる。
 */
function assertActionForm(HTMLDocument $dom, string $action): void
{
    $form = componentElement($dom, 'form');
    expect($form->getAttribute('method'))->toBe('POST')
        ->and($form->getAttribute('action'))->toBe($action)
        ->and($form->getAttribute('x-data'))->toBe('actionForm');

    expect(componentElement($dom, 'form input[type="hidden"][name="_token"]')->getAttribute('value'))->toBe(session()->token())
        ->and((string) session()->token())->not->toBe('');
}

describe('x-action-form', function (): void {
    it('POST と CSRF の hidden と送るボタンを出す', function (): void {
        $dom = renderComponent($this, '<x-action-form action="/kitchen/made" submit="この数で作ります"><input type="hidden" name="day" value="2026-12-03"></x-action-form>');

        assertActionForm($dom, '/kitchen/made');
        $form = componentElement($dom, 'form');
        expect($form->getAttribute('x-on:submit'))->toBe('submit')
            ->and($form->getAttribute('data-submit-label'))->toBe('この数で作ります');

        expect(componentElement($dom, 'form input[name="day"]')->getAttribute('value'))->toBe('2026-12-03');

        $button = componentElement($dom, 'form button');
        expect($button->getAttribute('type'))->toBe('submit')
            ->and($button->getAttribute('class'))->toBe('btn btn--fill')
            ->and(trim(componentElement($dom, 'form button [x-text]')->textContent))->toBe('この数で作ります')
            ->and(componentElement($dom, 'form button [x-text]')->getAttribute('x-text'))->toBe('submitText');
    });

    it('送っている間は押せない形と分け、aria-busy と btn--busy を付け、幅を変えない', function (): void {
        $dom = renderComponent($this, '<x-action-form action="/x" submit="作る"></x-action-form>');

        $form = componentElement($dom, 'form');
        expect($form->getAttribute('data-busy-label'))->toBe('送っています');

        // 押せない（aria-disabled）の灰の形にしない。塗りのまま aria-busy と btn--busy を付ける
        $button = componentElement($dom, 'form button');
        expect($button->hasAttribute('x-bind:aria-disabled'))->toBeFalse()
            ->and($button->hasAttribute('aria-disabled'))->toBeFalse()
            ->and($button->getAttribute('x-bind:aria-busy'))->toBe('busy')
            ->and($button->getAttribute('x-bind:class'))->toBe('busyClass');

        // 替わる字（今の字と「送っています」）を重ねて置き、長い方の幅を取る。幅を取る字は読み上げない
        $label = componentElement($dom, 'form button > .btn__label');
        expect($label->children->length)->toBe(2)
            ->and($label->children->item(0)?->getAttribute('x-text'))->toBe('submitText');

        $sizer = componentElement($dom, 'form button .btn__sizer');
        expect($sizer->getAttribute('aria-hidden'))->toBe('true')
            ->and(trim($sizer->textContent))->toBe($form->getAttribute('data-busy-label'));
    });

    it('submit を渡さなければ送るボタンを出さない', function (): void {
        $dom = renderComponent($this, '<x-action-form action="/x"><input type="hidden" name="a" value="1"></x-action-form>');

        expect($dom->querySelector('button'))->toBeNull()
            ->and(componentElement($dom, 'form')->hasAttribute('data-submit-label'))->toBeFalse();
    });

    it('notice の名前が合う flash だけを知らせに出し、取り消すの POST を付ける', function (): void {
        $dom = renderComponent($this, '<x-action-form action="/x" submit="作り終えました" notice="made"></x-action-form>', [
            'notice' => ['for' => 'made', 'text' => '作り終えました', 'undo' => '/kitchen/made/undo'],
        ]);

        $notice = componentElement($dom, '.notice');
        expect($notice->getAttribute('class'))->toBe('notice')
            ->and($notice->getAttribute('role'))->toBe('status')
            // PRG の後のページで読み上げさせる: フォーカスを受けられる形にし、読み込みで移す（app.js の flashNotice）
            ->and($notice->getAttribute('tabindex'))->toBe('-1')
            ->and($notice->getAttribute('x-data'))->toBe('flashNotice')
            ->and(trim(componentElement($dom, '.notice .grow')->textContent))->toBe('作り終えました');

        $undo = componentElement($dom, '.notice form');
        expect($undo->getAttribute('method'))->toBe('POST')
            ->and($undo->getAttribute('action'))->toBe('/kitchen/made/undo')
            ->and($undo->getAttribute('x-data'))->toBe('actionForm')
            ->and(componentElement($dom, '.notice form input[name="_token"]')->getAttribute('value'))->toBe(session()->token());

        $undoButton = componentElement($dom, '.notice form button');
        expect($undoButton->getAttribute('type'))->toBe('submit')
            ->and($undoButton->getAttribute('class'))->toBe('btn btn--text')
            ->and(trim($undoButton->textContent))->toBe('取り消す');
    });

    it('notice の名前が違う flash・名前を渡さない form には知らせを出さない', function (string $template): void {
        $dom = renderComponent($this, $template, ['notice' => ['for' => 'made', 'text' => '作り終えました', 'undo' => '/undo']]);

        expect($dom->querySelector('.notice'))->toBeNull()
            ->and($dom->querySelectorAll('form')->length)->toBe(1);
    })->with([
        '違う名前' => '<x-action-form action="/x" submit="送る" notice="delivered"></x-action-form>',
        '名前なし' => '<x-action-form action="/x" submit="送る"></x-action-form>',
    ]);

    it('undo が無い知らせには取り消すを出さない', function (): void {
        $dom = renderComponent($this, '<x-action-form action="/x" notice="saved"></x-action-form>', ['notice' => ['for' => 'saved', 'text' => '保存しました']]);

        expect(trim(componentElement($dom, '.notice .grow')->textContent))->toBe('保存しました')
            ->and($dom->querySelector('.notice form'))->toBeNull()
            ->and($dom->querySelector('.notice button'))->toBeNull();
    });

    it('知らせの tone で形を替え、知らない tone は ok にする', function (mixed $tone, string $class, bool $check): void {
        $dom = renderComponent($this, '<x-action-form action="/x" notice="t"></x-action-form>', ['notice' => ['for' => 't', 'text' => '休みにしました', 'tone' => $tone]]);

        expect(componentElement($dom, '.notice')->getAttribute('class'))->toBe($class)
            ->and($dom->querySelector('.notice svg.ok') !== null)->toBe($check);
    })->with([
        'quiet' => ['quiet', 'notice notice--quiet', false],
        'alert' => ['alert', 'notice notice--alert', false],
        'ok' => ['ok', 'notice', true],
        '知らない字' => ['loud', 'notice', true],
        '字でない' => [1, 'notice', true],
    ]);

    it('形の崩れた flash は知らせに出さない', function (mixed $flash): void {
        $dom = renderComponent($this, '<x-action-form action="/x" notice="made"></x-action-form>', ['notice' => $flash]);

        expect($dom->querySelector('.notice'))->toBeNull();
    })->with([
        '字だけ' => ['作り終えました'],
        'text が無い' => [['for' => 'made']],
        'text が字でない' => [['for' => 'made', 'text' => ['x']]],
    ]);

    it('知らせの字と取り消すの URL を escape する', function (): void {
        componentRoute('/__test/notice-escape', '<x-action-form action="/x" notice="made"></x-action-form>');

        $content = (string) $this->withSession(['notice' => [
            'for' => 'made',
            'text' => '<script>alert(1)</script>',
            'undo' => '/undo"><script>alert(2)</script>',
        ]])->get('/__test/notice-escape')->assertStatus(200)->getContent();

        expect($content)->not->toContain('<script>')
            ->and($content)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
    });
});

describe('x-confirm-twice', function (): void {
    it('2 段の形（1 回目の字と、もう一度押させる字）を POST の form の中に出す', function (): void {
        $dom = renderComponent($this, '<x-confirm-twice action="/kitchen/made/undo" label="取り消す" confirm="もう一度押すと取り消します" variant="text"><input type="hidden" name="day" value="2026-12-03"></x-confirm-twice>');

        assertActionForm($dom, '/kitchen/made/undo');
        expect(componentElement($dom, 'form input[name="day"]')->getAttribute('value'))->toBe('2026-12-03');

        $confirm = componentElement($dom, 'form [x-data="confirmTwice"]');
        expect($confirm->getAttribute('data-label'))->toBe('取り消す')
            ->and($confirm->getAttribute('data-confirm'))->toBe('もう一度押すと取り消します');

        $button = componentElement($dom, '[x-data="confirmTwice"] button');
        expect($button->getAttribute('type'))->toBe('submit')
            ->and($button->getAttribute('class'))->toBe('btn btn--text')
            ->and($button->getAttribute('x-on:click'))->toBe('press')
            ->and(trim(componentElement($dom, '[x-data="confirmTwice"] button [x-text]')->textContent))->toBe('取り消す')
            ->and(componentElement($dom, '[x-data="confirmTwice"] button [x-text]')->getAttribute('x-text'))->toBe('text');

        // 1 回目のあとの形（btn--armed）と送っている間の形（btn--busy）は stateClass で付ける。押せない形にしない
        expect($button->getAttribute('x-bind:class'))->toBe('stateClass')
            ->and($button->getAttribute('x-bind:aria-busy'))->toBe('busy')
            ->and($button->hasAttribute('x-bind:aria-disabled'))->toBeFalse();

        // 1 回目の字は role="status" で読み上げる
        $live = componentElement($dom, '[x-data="confirmTwice"] [aria-live="polite"]');
        expect($live->getAttribute('role'))->toBe('status')
            ->and($live->getAttribute('x-text'))->toBe('announce')
            ->and(trim($live->textContent))->toBe('');

        // 字が替わっても幅を変えない: もう一度押させる字と「送っています」を重ねて置く（読み上げない）
        $sizers = $dom->querySelectorAll('[x-data="confirmTwice"] button .btn__sizer');
        expect($sizers->length)->toBe(2);
        $texts = [];
        foreach ($sizers as $sizer) {
            expect($sizer->getAttribute('aria-hidden'))->toBe('true');
            $texts[] = trim($sizer->textContent);
        }
        expect($texts)->toBe(['もう一度押すと取り消します', componentElement($dom, 'form')->getAttribute('data-busy-label')]);

        // 送るボタンは 1 つだけ（<x-action-form> の送るボタンを重ねない）
        expect($dom->querySelectorAll('button')->length)->toBe(1);
    });
});

describe('x-toggle-form', function (): void {
    it('外れたら 0・入ったら 1 を送る切り替えと、JS が無いときの保存のボタンを出す', function (bool $checked): void {
        $dom = renderComponent($this, '<x-toggle-form action="/kitchen/menu/1/open" name="open" label="唐揚げ弁当を出す" :checked="'.($checked ? 'true' : 'false').'" />');

        assertActionForm($dom, '/kitchen/menu/1/open');
        expect(componentElement($dom, 'form input[type="hidden"][name="open"]')->getAttribute('value'))->toBe('0');

        $checkbox = componentElement($dom, 'form .toggle input[type="checkbox"]');
        expect($checkbox->getAttribute('name'))->toBe('open')
            ->and($checkbox->getAttribute('value'))->toBe('1')
            ->and($checkbox->hasAttribute('checked'))->toBe($checked)
            ->and($checkbox->getAttribute('aria-label'))->toBe('唐揚げ弁当を出す')
            ->and($checkbox->getAttribute('x-on:change'))->toBe('autosave');

        expect(trim(componentElement($dom, '.toggle .on')->textContent))->toBe('出す')
            ->and(trim(componentElement($dom, '.toggle .off')->textContent))->toBe('休み');

        // requestSubmit の無いブラウザでは、app.js がこの隠れたボタンを data-submit-fallback で探して押す
        $fallback = componentElement($dom, 'form button');
        expect($fallback->getAttribute('type'))->toBe('submit')
            ->and($fallback->getAttribute('x-show'))->toBe('fallback')
            ->and($fallback->hasAttribute('data-submit-fallback'))->toBeTrue()
            ->and(trim($fallback->textContent))->toBe('保存する')
            ->and($dom->querySelectorAll('[data-submit-fallback]')->length)->toBe(1);
    })->with(['入っている' => true, '外れている' => false]);

    it('hidden の 0 を checkbox の 1 より前に置く（入っていれば後の 1 が勝つ）', function (): void {
        $dom = renderComponent($this, '<x-toggle-form action="/x" name="open" label="出す" />');

        $inputs = $dom->querySelectorAll('form [name="open"]');
        expect($inputs->length)->toBe(2)
            ->and($inputs->item(0)?->getAttribute('type'))->toBe('hidden')
            ->and($inputs->item(0)?->getAttribute('value'))->toBe('0')
            ->and($inputs->item(1)?->getAttribute('type'))->toBe('checkbox')
            ->and($inputs->item(1)?->getAttribute('value'))->toBe('1');
    });
});

describe('x-button', function (): void {
    it('主は fill・副は outline・字は text の形で出す', function (string $template, string $class): void {
        $dom = renderComponent($this, $template);

        $button = componentElement($dom, 'button');
        expect($button->getAttribute('class'))->toBe($class)
            ->and($button->getAttribute('type'))->toBe('button');
    })->with([
        '主' => ['<x-button>決める</x-button>', 'btn btn--fill'],
        '副' => ['<x-button variant="outline">弁当を足す</x-button>', 'btn btn--outline'],
        '字' => ['<x-button variant="text">取り消す</x-button>', 'btn btn--text'],
        '幅を中身に' => ['<x-button variant="outline" auto>足す</x-button>', 'btn btn--outline btn--auto'],
    ]);

    it('href を渡すとリンクで出す', function (): void {
        $dom = renderComponent($this, '<x-button href="/kitchen/day/2026-12-03" variant="outline">届け先へ</x-button>');

        $link = componentElement($dom, 'a');
        expect($link->getAttribute('href'))->toBe('/kitchen/day/2026-12-03')
            ->and($link->getAttribute('class'))->toBe('btn btn--outline')
            ->and($link->hasAttribute('type'))->toBeFalse()
            ->and($dom->querySelector('button'))->toBeNull();
    });

    it('知らない variant と type は描く前に止める', function (string $template, string $message): void {
        expect(fn () => Blade::render($template))->toThrow(ViewException::class, $message);
    })->with([
        'variant' => ['<x-button variant="danger">消す</x-button>', 'variant'],
        'type' => ['<x-button type="reset">戻す</x-button>', 'type'],
    ]);
});

describe('x-tip', function (): void {
    it('ⓘ を details と summary で出し、読み上げの名前と中身を付ける', function (): void {
        $dom = renderComponent($this, '<x-tip label="確定のこと" class="extra">12:00 で締め切った数</x-tip>');

        $details = componentElement($dom, 'details');
        expect($details->getAttribute('class'))->toBe('tip extra')
            ->and($details->hasAttribute('open'))->toBeFalse();

        $summary = componentElement($dom, 'details > summary');
        expect($summary->getAttribute('class'))->toBe('info')
            ->and(trim(componentElement($dom, 'summary .sr')->textContent))->toBe('確定のこと')
            ->and(componentElement($dom, 'summary svg.ico')->getAttribute('aria-hidden'))->toBe('true')
            ->and(componentElement($dom, 'summary svg use')->getAttribute('href'))->toBe('#i-info');

        $box = componentElement($dom, 'details > p');
        expect($box->getAttribute('class'))->toBe('tip-box tip-box--float')
            ->and(trim($box->textContent))->toBe('12:00 で締め切った数');

        // label の中の checkbox の形は使わない
        expect($dom->querySelector('input'))->toBeNull()
            ->and($dom->querySelector('label'))->toBeNull();
    });

    it('名前と中身を escape する', function (): void {
        Route::middleware('web')->get('/__test/tip-escape', fn (): string => Blade::render('<x-tip :label="$label">{{ $text }}</x-tip>', [
            'label' => '<script>alert(1)</script>',
            'text' => '<script>alert(2)</script>',
        ]));

        $content = (string) $this->get('/__test/tip-escape')->assertStatus(200)->getContent();

        expect($content)->not->toContain('<script>')
            ->and($content)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->and($content)->toContain('&lt;script&gt;alert(2)&lt;/script&gt;');
    });
});

describe('x-field', function (): void {
    beforeEach(function (): void {
        componentRoute('/__test/field', <<<'BLADE'
            <x-field name="shop_name" label="店の名前" required autocomplete="organization" />
            <x-field name="price" label="値段" value="650" inputmode="numeric" />
            <x-field name="password" label="パスワード" type="password" />
            <x-field name="items[0][qty]" label="数" />
            BLADE);

        Route::middleware('web')->post('/__test/field', function (Request $request): void {
            $request->validate([
                'shop_name' => ['required'],
                'price' => ['integer'],
                'password' => ['min:8'],
                'items.0.qty' => ['integer'],
            ], [
                'shop_name.required' => '店の名前を入れてください',
                'price.integer' => '値段を数字で入れてください',
                'password.min' => '短すぎます',
                'items.0.qty.integer' => '数を数字で入れてください',
            ]);
        });
    });

    it('ラベルと入力を id で結び、必須の印と渡した属性を付ける', function (): void {
        $dom = componentDom((string) $this->get('/__test/field')->assertStatus(200)->getContent());

        $label = componentElement($dom, 'label[for="f-shop_name"]');
        expect(trim(componentElement($dom, 'label[for="f-shop_name"] .req')->textContent))->toBe('必須')
            ->and($label->getAttribute('class'))->toBe('label');

        $input = componentElement($dom, '#f-shop_name');
        expect($input->getAttribute('name'))->toBe('shop_name')
            ->and($input->getAttribute('type'))->toBe('text')
            ->and($input->getAttribute('class'))->toBe('input')
            ->and($input->hasAttribute('required'))->toBeTrue()
            ->and($input->getAttribute('autocomplete'))->toBe('organization')
            ->and($input->hasAttribute('aria-invalid'))->toBeFalse()
            ->and($input->hasAttribute('aria-describedby'))->toBeFalse();

        $price = componentElement($dom, '#f-price');
        expect($price->getAttribute('value'))->toBe('650')
            ->and($price->hasAttribute('required'))->toBeFalse()
            ->and($price->getAttribute('inputmode'))->toBe('numeric')
            ->and($dom->querySelector('label[for="f-price"] .req'))->toBeNull();

        expect(componentElement($dom, '#f-items-0-qty')->getAttribute('name'))->toBe('items[0][qty]')
            ->and($dom->querySelector('.error'))->toBeNull();
    });

    it('検証のエラーを項目の下に「＊」で出し、aria で結び、前の入力を戻す（password は戻さない）', function (): void {
        $response = $this->from('/__test/field')
            ->followingRedirects()
            ->post('/__test/field', ['shop_name' => '', 'price' => '六百五十', 'password' => 'short', 'items' => [['qty' => 'x']]])
            ->assertStatus(200);
        $dom = componentDom((string) $response->getContent());

        foreach ([
            'f-shop_name' => '＊店の名前を入れてください',
            'f-price' => '＊値段を数字で入れてください',
            'f-password' => '＊短すぎます',
            'f-items-0-qty' => '＊数を数字で入れてください',
        ] as $id => $message) {
            $input = componentElement($dom, "#{$id}");
            expect($input->getAttribute('aria-invalid'))->toBe('true')
                ->and($input->getAttribute('aria-describedby'))->toBe("{$id}-err");

            $error = componentElement($dom, "#{$id}-err");
            expect($error->getAttribute('class'))->toBe('error')
                ->and(trim($error->textContent))->toBe($message);
        }

        expect(componentElement($dom, '#f-price')->getAttribute('value'))->toBe('六百五十')
            ->and(componentElement($dom, '#f-items-0-qty')->getAttribute('value'))->toBe('x')
            ->and(componentElement($dom, '#f-password')->hasAttribute('value'))->toBeFalse();
    });
});

describe('/__ui（見本の部品の一覧）', function (): void {
    it('local のときだけ置かれ、部品を並べ、押すと知らせを出して戻る', function (): void {
        $this->app['env'] = 'local';
        Route::middleware('web')->group(base_path('routes/web.php'));

        $dom = componentDom((string) $this->get('/__ui')->assertStatus(200)->getContent());

        expect($dom->querySelectorAll('form[x-data="actionForm"]')->length)->toBeGreaterThanOrEqual(5)
            ->and($dom->querySelector('[x-data="confirmTwice"]'))->not->toBeNull()
            // 送っている間・2 回押す操作の 1 回目・ⓘ・状態の点（札なしと 4 つ）を並べる
            ->and($dom->querySelector('button.btn--fill.btn--busy[aria-busy="true"]'))->not->toBeNull()
            ->and($dom->querySelector('button.btn--armed'))->not->toBeNull()
            ->and($dom->querySelector('details.tip > summary.info'))->not->toBeNull()
            ->and($dom->querySelector('span[class="state"]'))->not->toBeNull()
            ->and($dom->querySelectorAll('.state--open, .state--fixed, .state--done, .state--alert')->length)->toBeGreaterThanOrEqual(4)
            ->and($dom->querySelector('.toggle input[type="checkbox"]'))->not->toBeNull()
            ->and($dom->querySelector('.field .input'))->not->toBeNull()
            ->and($dom->querySelector('.notice'))->toBeNull();

        // local では CSRF の検査が効くので、描いた form の token を送る
        $token = componentElement($dom, 'form input[name="_token"]')->getAttribute('value');
        $dom = componentDom((string) $this->followingRedirects()
            ->post('/__ui', ['_token' => $token, 'demo' => 'toggle', 'open' => '0'])
            ->assertStatus(200)
            ->getContent());

        expect($dom->querySelectorAll('.notice')->length)->toBe(1)
            ->and(componentElement($dom, '.notice')->getAttribute('class'))->toBe('notice notice--quiet')
            ->and(trim(componentElement($dom, '.notice .grow')->textContent))->toBe('休みにしました')
            ->and(componentElement($dom, '.notice form')->getAttribute('action'))->toBe(url('/__ui'));
    });
});
