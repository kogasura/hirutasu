<?php

declare(strict_types=1);

use Dom\HTMLDocument;

/*
| トップの画面（GET /）と、404 の画面からトップへのリンク（docs/plan/url-design.md の §3 の B・C・§5）。
| 守りのヘッダの全体は SecurityHeadersTest、<meta> の noindex は LayoutTest で見る。
*/

/**
 * 画面の中の a の href を全部、出てくる順に返す。
 *
 * @return list<string>
 */
function topPageLinks(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $hrefs = [];

    foreach ($dom->querySelectorAll('a[href]') as $link) {
        $hrefs[] = (string) $link->getAttribute('href');
    }

    return $hrefs;
}

describe('トップの画面', function (): void {
    it('200 で、現場の QR からの注文の案内を出す', function (): void {
        $this->get('/')
            ->assertOk()
            ->assertSee('<h1>昼タス</h1>', false)
            ->assertSee('現場の QR からご注文ください。');
    });

    it('お店の方の入口（ログイン・登録）と、表記・プライバシーへのリンクを出す', function (): void {
        $html = (string) $this->get('/')->assertOk()->getContent();

        expect(topPageLinks($html))->toBe([
            route('public.kitchen.login'),
            route('public.kitchen.signup'),
            route('public.guest.legal'),
            route('public.guest.privacy'),
        ]);
    });

    it('運営者の入口（/ops）へのリンクを出さない', function (): void {
        $html = (string) $this->get('/')->assertOk()->getContent();

        expect($html)->not->toContain('/ops')
            ->and($html)->not->toContain(route('public.ops.login'));
    });

    it('公開の前も後も、X-Robots-Tag: noindex を付ける', function (bool $launched): void {
        config(['hirutasu.launched' => $launched]);

        $this->get('/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    })->with(['公開の前' => false, '公開の後' => true]);
});

describe('404 の画面', function (): void {
    it('トップへのリンクを 1 つだけ出し、表記とプライバシーのリンクも残す', function (): void {
        $html = (string) $this->get('/no-such-page')->assertNotFound()->getContent();
        $links = topPageLinks($html);

        expect(array_count_values($links)[route('public.home')] ?? 0)->toBe(1)
            ->and($links)->toContain(route('public.guest.legal'), route('public.guest.privacy'))
            ->and($html)->toContain('トップへ')
            ->and($html)->not->toContain('/ops');
    });

    it('公開の後も、X-Robots-Tag: noindex を付ける', function (): void {
        config(['hirutasu.launched' => true]);

        $this->get('/no-such-page')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex');
    });
});
