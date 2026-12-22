<?php

declare(strict_types=1);

/*
| トップの画面（GET /）＝サービスの紹介（D-102・docs/plan/url-design.md の §3 の B）。
| 守りのヘッダの全体は SecurityHeadersTest、<meta> の noindex は UiFoundationTest で見る。
*/

describe('トップの画面', function (): void {
    it('200 で、サービスの紹介と、現場の QR からの注文の案内を出す（D-102）', function (): void {
        $this->get('/')
            ->assertOk()
            ->assertSee('<h1><span>現場のお昼を、</span><span>スマホで注文。</span></h1>', false)
            ->assertSee('現場の QR からご注文ください。')
            ->assertSee('ご注文の流れ')
            ->assertSee('css/landing.css', false);
    });

    it('公開の前は「試験中」の帯を出し、公開の後は出さない', function (): void {
        $this->get('/')->assertOk()->assertSee('試験中（お金は動きません）');

        config(['hirutasu.launched' => true]);

        $this->get('/')->assertOk()->assertDontSee('試験中');
    });

    it('運営者の入口（/ops）へのリンクを出さない', function (): void {
        $html = (string) $this->get('/')->assertOk()->getContent();

        expect($html)->not->toContain('/ops');
    });

    it('お店の方の入口はログインだけで、登録は入口を開けても出さない', function (): void {
        config(['hirutasu.kitchen_self_signup' => true]);

        $this->get('/')->assertOk()
            ->assertSee('href="'.route('public.kitchen.login').'"', false)
            ->assertDontSee('/kitchen/signup', false);
    });
});
