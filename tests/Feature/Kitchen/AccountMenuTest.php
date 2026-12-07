<?php

declare(strict_types=1);

use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Operator;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// 右上の店の名前のメニュー（layouts/partials/shopname.blade.php・設計書 §13-2）: 弁当屋がログインしている画面では、
// 店の名前（details の summary）を押すと「ログアウト」（POST・CSRF）が開く。ログインしていない画面と運営の画面は字だけ。

function accountMenuDom(string $html): HTMLDocument
{
    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

describe('弁当屋がログインしている画面', function (): void {
    beforeEach(function (): void {
        $this->kitchen = Kitchen::factory()->create(['name' => 'おんたけ弁当']);
        $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $this->kitchen->id]), 'kitchen');
    });

    it('appbar の店の名前は details で、開くとログアウトの form（POST・CSRF）がある', function (string $url): void {
        $dom = accountMenuDom((string) $this->get($url)->assertOk()->getContent());
        $menu = $dom->querySelector('header.appbar details.account');
        $form = $menu?->querySelector('.account__box form[action="'.route('kitchen.logout').'"]');

        expect($menu)->not->toBeNull()
            ->and($menu?->getAttribute('x-data'))->toBe('accountMenu')
            ->and($menu?->hasAttribute('open'))->toBeFalse()
            // 読み上げは「おんたけ弁当（メニュー）」
            ->and(trim((string) $menu?->querySelector('summary')?->textContent))->toBe('おんたけ弁当（メニュー）')
            ->and($menu?->querySelector('summary .sr')?->textContent)->toBe('（メニュー）')
            ->and(strtoupper((string) $form?->getAttribute('method')))->toBe('POST')
            ->and($form?->querySelector('input[type="hidden"][name="_token"]')?->getAttribute('value'))->toBe(session()->token())
            ->and(trim((string) $form?->querySelector('button[type="submit"]')?->textContent))->toContain('ログアウト')
            // ログアウトの form は画面に 1 つだけ（本文には置かない）
            ->and($dom->querySelectorAll('form[action="'.route('kitchen.logout').'"]'))->toHaveCount(1)
            ->and($dom->querySelectorAll('header .shopname'))->toHaveCount(1);
    })->with([
        '今日' => ['/kitchen'],
        'お店' => ['/kitchen/shop'],
        '戻るのある画面（毎週の休み）' => ['/kitchen/shop/weekdays'],
        'お店の情報の編集' => ['/kitchen/shop/edit'],
    ]);

    it('戻るのある画面では、戻るの右に置く', function (): void {
        $dom = accountMenuDom((string) $this->get('/kitchen/shop/weekdays')->assertOk()->getContent());

        expect($dom->querySelector('header.appbar--sub > a.back + details.account'))->not->toBeNull();
    });

    it('添え字の無い画面（弁当を直す）でも、店の名前でメニューを出す', function (): void {
        $item = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '唐揚げ弁当']);
        $dom = accountMenuDom((string) $this->get(route('kitchen.menu.edit', ['menuItem' => $item->id]))->assertOk()->getContent());

        expect(trim((string) $dom->querySelector('header details.account summary')?->textContent))->toBe('おんたけ弁当（メニュー）')
            ->and($dom->querySelectorAll('form[action="'.route('kitchen.logout').'"]'))->toHaveCount(1);
    });

    it('品目の写真の画面は、添え字が品目の名前なので字だけにする', function (): void {
        $item = MenuItem::factory()->create(['kitchen_id' => $this->kitchen->id, 'name' => '唐揚げ弁当']);
        $dom = accountMenuDom((string) $this->get(route('kitchen.menu.photo', ['menuItem' => $item->id]))->assertOk()->getContent());

        expect($dom->querySelector('details.account'))->toBeNull()
            ->and(trim((string) $dom->querySelector('header .shopname')?->textContent))->toBe('唐揚げ弁当');
    });

    it('メニューからのログアウトは、ログインを外してログインの画面へ戻す', function (): void {
        $dom = accountMenuDom((string) $this->get('/kitchen/shop')->assertOk()->getContent());
        $form = $dom->querySelector('details.account form');

        $this->post((string) $form?->getAttribute('action'), ['_token' => session()->token()])
            ->assertRedirect(route('public.kitchen.login'));
        $this->assertGuest('kitchen');
    });
});

it('名前が空の店でも、お店の画面の右上から「アカウント」としてログアウトできる', function (): void {
    $kitchen = Kitchen::factory()->create(['name' => '']);
    $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]), 'kitchen');
    $dom = accountMenuDom((string) $this->get('/kitchen/shop')->assertOk()->getContent());

    expect(trim((string) $dom->querySelector('header details.account summary')?->textContent))->toBe('アカウント（メニュー）')
        ->and($dom->querySelectorAll('form[action="'.route('kitchen.logout').'"]'))->toHaveCount(1);
});

it('店の名前の & や < は、右上で二重にエスケープせず、そのままの字で出す', function (): void {
    $kitchen = Kitchen::factory()->create(['name' => "A&B's <b>弁当"]);
    $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]), 'kitchen');
    $html = (string) $this->get('/kitchen/shop')->assertOk()->getContent();
    $dom = accountMenuDom($html);

    expect($dom->querySelector('header details.account summary .shopname')?->textContent)->toBe("A&B's <b>弁当")
        ->and($dom->querySelector('header details.account summary b'))->toBeNull()
        ->and($html)->not->toContain('&amp;amp;');
});

describe('ログインしていない画面と運営の画面', function (): void {
    it('ログインの画面の添え字は字だけで、details もログアウトも無い', function (): void {
        $dom = accountMenuDom((string) $this->get('/kitchen/login')->assertOk()->getContent());

        expect($dom->querySelector('details.account'))->toBeNull()
            ->and(trim((string) $dom->querySelector('header.appbar > span.shopname')?->textContent))->toBe('お店の方')
            ->and($dom->querySelector('form[action="'.route('kitchen.logout').'"]'))->toBeNull();
    });

    it('運営の画面の添え字は字だけで、弁当屋のメニューを出さない', function (): void {
        $dom = accountMenuDom((string) $this->actingAs(Operator::factory()->create(), 'operator')->get('/ops')->assertOk()->getContent());

        expect($dom->querySelector('details.account'))->toBeNull()
            ->and(trim((string) $dom->querySelector('header.appbar > span.shopname')?->textContent))->toBe('運営')
            ->and($dom->querySelector('form[action="'.route('kitchen.logout').'"]'))->toBeNull();
    });
});
