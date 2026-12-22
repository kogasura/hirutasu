<?php

declare(strict_types=1);

/*
| トップの画面（GET /）（docs/plan/url-design.md の §3 の B）。
| 守りのヘッダの全体は SecurityHeadersTest、<meta> の noindex は UiFoundationTest で見る。
*/

describe('トップの画面', function (): void {
    it('200 で、現場の QR からの注文の案内を出す', function (): void {
        $this->get('/')
            ->assertOk()
            ->assertSee('<h1>昼タス</h1>', false)
            ->assertSee('現場の QR からご注文ください。');
    });

    it('運営者の入口（/ops）へのリンクを出さない', function (): void {
        $html = (string) $this->get('/')->assertOk()->getContent();

        expect($html)->not->toContain('/ops');
    });

    it('お店の登録は、入口が閉じている既定では出さず、開けると出す（D-101）', function (): void {
        $this->get('/')->assertOk()->assertSee('ログイン')
            ->assertDontSee('お店の登録')
            ->assertDontSee('/kitchen/signup', false);

        config(['hirutasu.kitchen_self_signup' => true]);

        $this->get('/')->assertOk()
            ->assertSee('href="'.route('public.kitchen.signup').'"', false)
            ->assertSee('お店の登録');
    });
});
