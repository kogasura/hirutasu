<?php

declare(strict_types=1);

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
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

describe('x-toggle-form', function (): void {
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

describe('x-tip', function (): void {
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
