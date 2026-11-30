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
    '通信は暗号にし、管理の画面はログインした人だけが開けます。氏名と電話番号は暗号にして残します。',
    '米国の会社に預けるので、米国の個人情報の制度を確かめたうえで、上の措置をとっています。',
];

/** /g/privacy の本文（.g-doc）を DOM で返す。 */
function privacyMeasuresDoc(string $html): Element
{
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('.g-doc');

    expect($doc)->not->toBeNull();
    assert($doc instanceof Element);

    return $doc;
}

/** 要素の上に details（ⓘ）か class="tip" の物があるか。 */
function privacyMeasuresInTip(Element $element): bool
{
    for ($node = $element; $node !== null; $node = $node->parentElement) {
        if ($node->tagName === 'DETAILS' || preg_match('/(^|\s)tip(\s|$)/', (string) $node->getAttribute('class')) === 1) {
            return true;
        }
    }

    return false;
}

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
            '取り決めの中身は、お求めに応じてお知らせします。',
            '<h2>残す期間</h2>',
            '<h2>安全管理の措置</h2>',
            ...PRIVACY_MEASURES_SAFETY,
            '<h2>そのほか</h2>',
        ], false);
})->with([
    'トライアル・版あり' => [false, true],
    'トライアル・版なし' => [false, false],
    '販売を始めた後・版あり' => [true, true],
    '販売を始めた後・版なし' => [true, false],
]);

it('措置の文は ⓘ に入れず、本文の地の字（.g-doc の段落と箇条）で出す', function (): void {
    config(['hirutasu.launched' => true]);
    Seller::factory()->create(['valid_from' => now()->subDay()]);

    $doc = privacyMeasuresDoc((string) $this->get('/g/privacy')->assertOk()->getContent());

    expect($doc->querySelectorAll('details, .tip, .tip-box'))->toHaveCount(0);

    // 外国の会社の表のすぐ後の段落（見本 l3 の〔 〕の場所）
    $foreign = $doc->querySelector('h2 + table + p');
    expect($foreign)->not->toBeNull();
    assert($foreign instanceof Element);
    expect($foreign->parentElement)->toBe($doc)
        ->and(privacyMeasuresInTip($foreign))->toBeFalse()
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
        expect(privacyMeasuresInTip($li))->toBeFalse();
        $items[] = trim((string) $li->textContent);
    }

    expect($items)->toBe(PRIVACY_MEASURES_SAFETY);
});

it('仮の文の注記（ファイルの頭のコメント）を画面に出さない', function (bool $launched): void {
    config(['hirutasu.launched' => $launched]);

    $this->get('/g/privacy')
        ->assertOk()
        ->assertDontSee('専門家')
        ->assertDontSee('仮の文')
        ->assertDontSee('A-21')
        ->assertDontSee('L-6')
        ->assertDontSee('{{--', false);
})->with(['トライアル' => false, '販売を始めた後' => true]);
