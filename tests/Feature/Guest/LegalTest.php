<?php

declare(strict_types=1);

use App\Domain\Seller\AddressMode;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| 特商法の表記（/legal）とプライバシー（/privacy）を HTTP で確かめる（設計書 §6-3 G-7・§9-10・M3 の計画 A-8）。
| HIRUTASU_LAUNCHED の 2 つで出す項目・トライアルで氏名と住所と電話が出ないこと・売り手の版が無いとき・
| 404 にもリンクが出ること・前の URL の転送を見る。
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

describe('トライアル（launched が true でない）', function (): void {
    beforeEach(function (): void {
        config(['hirutasu.launched' => false]);
    });

    it('表記は「試験中のため、販売はしていません」だけで、氏名・住所・電話・メールを出さない', function (): void {
        legalTestSeller(['address_mode' => AddressMode::Shown]);

        $this->get('/legal')
            ->assertOk()
            ->assertSee('<title>特定商取引法に基づく表記｜ひるたす</title>', false)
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
        legalTestSeller(['address_mode' => AddressMode::Shown, 'trade_name' => 'ひるたす木曽']);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('<title>プライバシー｜ひるたす</title>', false)
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertSee('ひるたす木曽。事業者の氏名と住所は、お求めに応じて遅滞なく回答します。')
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
            ->assertSeeInOrder(['販売業者', '山田 太郎（屋号 ひるたす）', '運営統括責任者', '山田 統括', '住所・電話', '請求があったら遅滞なく開示します', 'メール', 'support@example.com'])
            ->assertSee('商品の価格に含みます（別にいただく費用はありません）')
            ->assertSee('1 品目 1〜99 食・1 回 20 種類まで')
            ->assertSee('ご注文のときにカードの利用枠を確保し、受付の締切の後に代金を確定します')
            ->assertSeeInOrder(['取消と返品', '代金はいただきません。期限の後は取り消せません。', 'その注文の代金の全額を返金します'])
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

    it('プライバシーは事業者の氏名を出し、住所は「お求めに応じて遅滞なく回答します」にする', function (): void {
        legalTestSeller(['address_mode' => AddressMode::Shown]);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('ひるたす（山田 太郎）。住所はお求めに応じて遅滞なく回答します。')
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
            ->assertSee('ひるたす。事業者の氏名と住所は、お求めに応じて遅滞なく回答します。')
            ->assertDontSee('連絡先は')
            ->assertDontSee('上のメールへ')
            ->assertDontSee('support@example.com')
            ->assertDontSee('山田');
    })->with(['販売を始めた後' => true]);

    it('表記も 200 で、版から出す行を出さない', function (bool $launched): void {
        config(['hirutasu.launched' => $launched]);

        $this->get('/legal')
            ->assertOk()
            ->assertDontSee('販売業者')
            ->assertDontSee('上のメールへ')
            ->assertSee('商品の価格に含みます（別にいただく費用はありません）');
    })->with(['販売を始めた後' => true]);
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
});

describe('前の URL', function (): void {
    it('前の URL は 301 で新しい URL へ送る', function (string $method, string $from, string $to): void {
        $this->call($method, $from)
            ->assertStatus(301)
            ->assertRedirect(route($to));
    })->with([
        ['GET', '/g/legal', 'public.guest.legal'],
        ['GET', '/g/privacy', 'public.guest.privacy'],
    ]);
});
