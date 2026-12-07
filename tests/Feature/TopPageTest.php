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
});
