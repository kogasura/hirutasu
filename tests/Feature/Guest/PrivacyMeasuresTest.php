<?php

declare(strict_types=1);

use App\Models\Seller;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| プライバシー（/g/privacy）の、外国の会社の措置の段落と「安全管理の措置」の節（個人情報保護法 32 条・28 条・M3 の計画 A-21）を HTTP で確かめる。
| HIRUTASU_LAUNCHED の 2 つと売り手の版の有無のどれでも出ること・ⓘ（details）に隠さず地の字で出すこと・
| 見本 l3 の並び（外国の会社の表のすぐ後）・頭のコメント（仮の文の注記）が画面に出ないことを見る。
*/

/** 外国の会社の措置の段落（地の字で出す文の頭） */
const PRIVACY_MEASURES_FOREIGN = 'Stripe と Resend とは、個人情報の扱いの取り決めを結び、日本の法と同じ水準の扱いを続けるよう求めています。';

/** 安全管理の措置の節に出す文 */
const PRIVACY_MEASURES_SAFETY = [
    '個人情報を扱う人を決め、漏れたときの報告と対応の手順を決めています。',
    '扱う人に、知った個人情報の秘密を守らせています。',
    '個人情報を扱う端末は、盗まれたり、ほかの人に見られたりしないようにしています。',
    '通信は暗号にし、管理の画面はログインした人だけが開けます。お店の方の氏名と電話番号は暗号にして残します。',
    '米国の会社に預けるので、米国の個人情報の制度を確かめたうえで、上の措置をとっています。',
];

it('外国の会社の措置と安全管理の措置を、版の有無と launched のどれでも出す', function (bool $launched, bool $withSeller): void {
    config(['hirutasu.launched' => $launched]);

    if ($withSeller) {
        Seller::factory()->create(['legal_name' => '山田 太郎', 'valid_from' => now()->subDay()]);
    }

    $this->get('/g/privacy')
        ->assertOk()
        ->assertSeeInOrder([
            '<h2>外国の会社</h2>',
            'Resend',
            PRIVACY_MEASURES_FOREIGN,
            '取り決めが守られているかと、米国の制度で妨げが無いかを、年に 1 回確かめます。',
            '米国には、国の全体にかかる個人情報の法律はありません（州ごとの法律があります）。',
            '取り決めの中身は、お求めに応じてお知らせします。',
            '<h2>残す期間</h2>',
            '<h2>安全管理の措置</h2>',
            ...PRIVACY_MEASURES_SAFETY,
            '<h2>そのほか</h2>',
        ], false)
        ->assertDontSee('専門家')
        ->assertDontSee('仮の文')
        ->assertDontSee('A-21')
        ->assertDontSee('L-6')
        ->assertDontSee('{{--', false);
})->with([
    'トライアル・版あり' => [false, true],
    'トライアル・版なし' => [false, false],
    '販売を始めた後・版あり' => [true, true],
    '販売を始めた後・版なし' => [true, false],
]);

it('措置の文は ⓘ に入れず、本文の地の字（.g-doc の段落と箇条）で出す', function (): void {
    config(['hirutasu.launched' => true]);
    Seller::factory()->create(['valid_from' => now()->subDay()]);

    $doc = HTMLDocument::createFromString((string) $this->get('/g/privacy')->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('.g-doc');
    expect($doc)->not->toBeNull();
    assert($doc instanceof Element);

    expect($doc->querySelectorAll('details, .tip, .tip-box'))->toHaveCount(0);
    expect($doc->closest('details, .tip, .tip-box'))->toBeNull();

    // 外国の会社の表のすぐ後の段落（見本 l3 の〔 〕の場所）
    $foreign = $doc->querySelector('h2 + table + p');
    expect($foreign)->not->toBeNull();
    assert($foreign instanceof Element);
    expect($foreign->parentElement)->toBe($doc)
        ->and($foreign->previousElementSibling?->previousElementSibling?->textContent)->toBe('外国の会社')
        ->and((string) $foreign->textContent)->toStartWith(PRIVACY_MEASURES_FOREIGN);

    // 安全管理の措置の見出しのすぐ後の箇条
    $heading = null;
    foreach ($doc->querySelectorAll('h2') as $h2) {
        if ($h2->textContent === '安全管理の措置') {
            $heading = $h2;
        }
    }
    expect($heading)->not->toBeNull();
    assert($heading instanceof Element);

    $list = $heading->nextElementSibling;
    expect($list?->tagName)->toBe('UL');
    assert($list instanceof Element);

    $items = [];
    foreach ($list->querySelectorAll('li') as $li) {
        $items[] = trim((string) $li->textContent);
    }

    expect($items)->toBe(PRIVACY_MEASURES_SAFETY);
});

it('ビューの頭のコメントに、措置の文が M6 の前に専門家の答えで直す仮の文だと書いてある', function (): void {
    $source = (string) file_get_contents(resource_path('views/g/privacy.blade.php'));

    expect(preg_match('/\A\{\{--(.*?)--\}\}/s', $source, $m))->toBe(1);

    $head = $m[1];
    expect($head)->toContain('仮')
        ->and($head)->toContain('M6 の前に専門家の答えで直す')
        ->and($head)->toContain('安全管理の措置')
        ->and($head)->toContain('外国の会社');
});

it('暗号にして残す氏名と電話番号は、注文者の物でなくお店の方の物だと書く', function (): void {
    // 注文者からは氏名も電話番号も受け取らない（D-42・「いただく情報と使い道」の表）。読み違えを防ぐため、持ち主を書く。
    $this->get('/g/privacy')
        ->assertOk()
        ->assertSee('お店の方の氏名と電話番号は暗号にして残します。', false)
        ->assertDontSee('開けます。氏名と電話番号は暗号にして残します。', false);
});
