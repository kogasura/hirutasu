<?php

declare(strict_types=1);

use App\Domain\Seller\AddressMode;
use App\Models\Kitchen;
use App\Models\KitchenAccount;
use App\Models\MenuItem;
use App\Models\Operator;
use App\Models\Seller;
use App\Models\Site;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/*
| 特商法の表記（/legal）とプライバシー（/privacy）を HTTP で確かめる（設計書 §6-3 G-7・§9-10・M3 の計画 A-8）。
| HIRUTASU_LAUNCHED の 2 つで出す項目・トライアルで氏名と住所と電話が出ないこと・売り手の版が無いとき・
| 店と運営者の 404 にもリンクが出ること・灰色の字が無いことを見る。
*/

/** 氏名・住所・電話まで入った売り手の版（販売を始めた後の形）。over で一部を替える。 */
function legalTestSeller(array $over = []): Seller
{
    return Seller::factory()->create([
        'legal_name' => '山田 太郎',
        'supervisor_name' => '山田 統括',
        'address_mode' => AddressMode::OnRequest,
        'notice_address' => '東京都千代田区丸の内 1-1-1',
        'notice_phone' => '050-1234-5678',
        'email' => 'support@example.com',
        'valid_from' => now()->subDay(),
        ...$over,
    ]);
}

/**
 * app.css の規則のうち、ページで使う class を含む物の color の値。注釈は外して見る。
 *
 * @return list<string> 「セレクタ => 値」
 */
function legalTestTextColors(string $html): array
{
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $classes = [];

    foreach ($dom->querySelectorAll('[class]') as $element) {
        foreach (preg_split('/\s+/', trim((string) $element->getAttribute('class'))) ?: [] as $class) {
            $classes[$class] = true;
        }
    }

    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path('css/app.css')));
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

    $colors = [];

    foreach ($rules as [, $selector, $body]) {
        preg_match_all('/\.([\w-]+)/', $selector, $used);

        if (array_intersect($used[1], array_keys($classes)) === []) {
            continue;
        }

        preg_match_all('/(?<![\w-])color\s*:\s*([^;]+)/', $body, $values);

        foreach ($values[1] as $value) {
            $colors[] = trim($selector).' => '.strtolower(trim($value));
        }
    }

    return $colors;
}

describe('トライアル（launched が true でない）', function (): void {
    beforeEach(function (): void {
        config(['hirutasu.launched' => false]);
    });

    it('表記は「試験中のため、販売はしていません」だけで、氏名・住所・電話・メールを出さない', function (): void {
        legalTestSeller(['address_mode' => AddressMode::Shown]);

        $this->get('/legal')
            ->assertOk()
            ->assertSee('<title>特定商取引法に基づく表記｜昼タス</title>', false)
            ->assertSee('<h1>特定商取引法に基づく表記</h1>', false)
            ->assertSee('試験中のため、販売はしていません。')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertDontSee('販売業者')
            ->assertDontSee('山田')
            ->assertDontSee('丸の内')
            ->assertDontSee('050-1234-5678')
            ->assertDontSee('support@example.com')
            ->assertSee('href="'.route('public.guest.privacy').'"', false);
    });

    it('プライバシーは屋号と連絡先のメールを出し、氏名と住所は「お求めに応じて遅滞なく回答します」にする', function (): void {
        legalTestSeller(['address_mode' => AddressMode::Shown, 'trade_name' => '昼タス木曽']);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('<title>プライバシー｜昼タス</title>', false)
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertSee('昼タス木曽。事業者の氏名と住所は、お求めに応じて遅滞なく回答します。')
            ->assertSee('連絡先は support@example.com です。')
            ->assertSee('開示・訂正・利用の停止のお求めと苦情は、上のメールへ。')
            ->assertSee('決済のとき Stripe の画面でメールとカードの情報を入れていただき')
            ->assertSee('Resend')
            ->assertSee('お弁当の日から 200 日')
            ->assertSee('事業を引き継ぐときは')
            ->assertDontSee('山田')
            ->assertDontSee('丸の内')
            ->assertDontSee('050-1234-5678')
            ->assertSee('href="'.route('public.guest.legal').'"', false);
    });
});

describe('販売を始めた後（launched が true）', function (): void {
    beforeEach(function (): void {
        config(['hirutasu.launched' => true]);
    });

    it('表記は今の版の販売業者・運営統括責任者・メールと、決まった項目を出す。住所と電話は請求で開示', function (): void {
        legalTestSeller();

        $this->get('/legal')
            ->assertOk()
            ->assertDontSee('試験中のため')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertSeeInOrder(['販売業者', '山田 太郎（屋号 昼タス）', '運営統括責任者', '山田 統括', '住所・電話', '請求があったら遅滞なく開示します', 'メール', 'support@example.com'])
            ->assertSee('商品の価格に含みます（別にいただく費用はありません）')
            ->assertSee('1 品目 1〜99 食・1 回 20 種類まで')
            ->assertSee('取消と返品')
            ->assertSee('受取番号を添えて上のメールへご連絡をお願いします。')
            ->assertDontSee('丸の内')
            ->assertDontSee('050-1234-5678');
    });

    it('住所と電話を出す版なら、表記に住所と電話を出す', function (): void {
        legalTestSeller(['address_mode' => AddressMode::Shown]);

        $this->get('/legal')
            ->assertOk()
            ->assertSeeInOrder(['住所・電話', '東京都千代田区丸の内 1-1-1', '050-1234-5678'])
            ->assertDontSee('請求があったら遅滞なく開示します');
    });

    it('使い始める日の前の版は使わず、今効いている版から出す', function (): void {
        legalTestSeller(['legal_name' => '前の 氏名', 'supervisor_name' => '前の 氏名', 'valid_from' => now()->subDays(10)]);
        legalTestSeller(['legal_name' => '先の 氏名', 'supervisor_name' => '先の 氏名', 'valid_from' => now()->addDay()]);

        $this->get('/legal')->assertOk()
            ->assertSee('前の 氏名（屋号 昼タス）')
            ->assertDontSee('先の 氏名');
    });

    it('プライバシーは事業者の氏名を出し、住所は「お求めに応じて遅滞なく回答します」にする', function (): void {
        legalTestSeller(['address_mode' => AddressMode::Shown]);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('昼タス（山田 太郎）。住所はお求めに応じて遅滞なく回答します。')
            ->assertSee('連絡先は support@example.com です。')
            ->assertDontSee('丸の内')
            ->assertDontSee('050-1234-5678');
    });
});

describe('売り手の版が無いとき', function (): void {
    it('プライバシーは 200 で、屋号は定数・メールの行を出さない', function (bool $launched): void {
        config(['hirutasu.launched' => $launched]);
        // 先の日から使う版は、今は無いのと同じ
        legalTestSeller(['valid_from' => now()->addDay()]);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('昼タス。事業者の氏名と住所は、お求めに応じて遅滞なく回答します。')
            ->assertDontSee('連絡先は')
            ->assertDontSee('上のメールへ')
            ->assertDontSee('support@example.com')
            ->assertDontSee('山田');
    })->with(['トライアル' => false, '販売を始めた後' => true]);

    it('表記も 200 で、版から出す行を出さない', function (bool $launched): void {
        config(['hirutasu.launched' => $launched]);

        $response = $this->get('/legal')->assertOk()->assertDontSee('販売業者')->assertDontSee('上のメールへ');

        if ($launched) {
            $response->assertSee('商品の価格に含みます（別にいただく費用はありません）');
        } else {
            $response->assertSee('試験中のため、販売はしていません。');
        }
    })->with(['トライアル' => false, '販売を始めた後' => true]);
});

describe('404 の画面', function (): void {
    /** 表記とプライバシーへのリンク */
    $links = function (): array {
        return [
            'href="'.route('public.guest.legal').'">特定商取引法に基づく表記</a>',
            'href="'.route('public.guest.privacy').'">プライバシー</a>',
        ];
    };

    it('ログインしていない 404 に、表記とプライバシーへのリンクを出す', function () use ($links): void {
        uiFoundationErrorPage($this, 404)->assertNotFound()
            ->assertSee('ページが見つかりません')
            ->assertSeeInOrder($links(), false);
    });

    it('店のオーナーの 404 にもリンクを出す', function () use ($links): void {
        $kitchen = Kitchen::factory()->create();
        $missing = MenuItem::factory()->create(['kitchen_id' => $kitchen->id])->id + 1;
        $this->actingAs(KitchenAccount::factory()->create(['kitchen_id' => $kitchen->id]), 'kitchen');

        $this->get(route('kitchen.menu.edit', ['menuItem' => $missing]))
            ->assertNotFound()
            ->assertSeeInOrder($links(), false);
    });

    it('運営者の 404 にもリンクを出す', function () use ($links): void {
        $missing = Site::factory()->create()->id + 1;
        $this->actingAs(Operator::factory()->create(), 'operator');

        $this->get('/ops/sites/'.$missing)
            ->assertNotFound()
            ->assertSeeInOrder($links(), false);
    });
});

describe('route と画面の決まり', function (): void {
    it('/legal と /privacy と前の URL の転送は anon_ip で数える', function (string $name): void {
        $route = Route::getRoutes()->getByName($name);

        expect($route)->not->toBeNull()
            ->and($route?->gatherMiddleware())->toContain('throttle:anon_ip');
    })->with(['public.guest.legal', 'public.guest.privacy', 'public.guest.legal.moved', 'public.guest.privacy.moved']);

    it('前の URL は 301 で新しい URL へ送る（GET と HEAD）', function (string $method, string $from, string $to): void {
        $this->call($method, $from)
            ->assertStatus(301)
            ->assertRedirect(route($to));
    })->with([
        ['GET', '/g/legal', 'public.guest.legal'],
        ['HEAD', '/g/legal', 'public.guest.legal'],
        ['GET', '/g/privacy', 'public.guest.privacy'],
        ['HEAD', '/g/privacy', 'public.guest.privacy'],
    ]);

    it('route 名は前のままで、新しい URL（/legal・/privacy）の字を指す。前の URL の転送先も同じ字', function (string $name, string $from, string $to): void {
        expect(route($name))->toBe(url($to));

        $this->get($from)
            ->assertStatus(301)
            ->assertHeader('Location', url($to));
    })->with([
        ['public.guest.legal', '/g/legal', '/legal'],
        ['public.guest.privacy', '/g/privacy', '/privacy'],
    ]);

    it('トップ・404・表記・プライバシーの画面のリンクは、字で /legal・/privacy を指し、/g/legal・/g/privacy を指さない', function (string $path): void {
        legalTestSeller();

        $html = $path === '404'
            ? (string) $this->get('/no-such-page')->assertNotFound()->getContent()
            : (string) $this->get($path)->assertOk()->getContent();

        $hrefs = [];
        foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('a[href]') as $link) {
            $hrefs[] = (string) $link->getAttribute('href');
        }

        $expected = match ($path) {
            '/legal' => [url('/privacy')],
            '/privacy' => [url('/legal')],
            default => [url('/legal'), url('/privacy')],
        };

        foreach ($expected as $href) {
            expect($hrefs)->toContain($href);
        }
        expect($html)->not->toContain('/g/legal')
            ->and($html)->not->toContain('/g/privacy');
    })->with(['/', '404', '/legal', '/privacy']);

    it('灰色の字が無い（style 属性が無く、使う class の字の色は灰でない色だけ）', function (string $path, bool $launched): void {
        config(['hirutasu.launched' => $launched]);
        legalTestSeller();

        $html = $path === '404'
            ? (string) uiFoundationErrorPage($this, 404)->assertNotFound()->getContent()
            : (string) $this->get($path)->assertOk()->getContent();

        $allowed = ['var(--text-1)', 'var(--text-2)', 'var(--text-3)', 'var(--key-900)', 'var(--key-1000)', 'var(--success)', 'var(--error)', 'var(--white)', 'inherit', 'currentcolor'];

        $colors = legalTestTextColors($html);

        expect($html)->not->toMatch('/\sstyle\s*=/i')
            // 何も見ずに通らないように（下のリンクの色は必ず当たる）
            ->and($colors)->toContain('.g-foot a => var(--key-900)');

        foreach ($colors as $color) {
            expect(in_array(explode(' => ', $color)[1], $allowed, true))->toBeTrue($color);
        }
    })->with([
        ['/legal', false],
        ['/legal', true],
        ['/privacy', false],
        ['/privacy', true],
        ['404', false],
    ]);
});
