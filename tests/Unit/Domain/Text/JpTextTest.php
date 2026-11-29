<?php

declare(strict_types=1);

use App\Domain\Text\JpText;

// 字の前後の空白の落とし方（\s・\p{Z}・\p{Cf}・\p{Cc}）を確かめる。

it('前後の空白を落とし、中の空白は残す（:dataset）', function (string $value, string $expected): void {
    expect(JpText::trim($value))->toBe($expected);
})->with([
    '空白が無い' => ['おんたけ弁当', 'おんたけ弁当'],
    '半角の空白' => ['  おんたけ弁当 ', 'おんたけ弁当'],
    '全角の空白' => ['　おんたけ弁当　', 'おんたけ弁当'],
    'タブと改行' => ["\t\nおんたけ弁当\r\n", 'おんたけ弁当'],
    'NBSP' => ["\u{00A0}おんたけ弁当\u{00A0}", 'おんたけ弁当'],
    'ゼロ幅の空白' => ["\u{200B}おんたけ弁当\u{200B}", 'おんたけ弁当'],
    'BOM' => ["\u{FEFF}おんたけ弁当", 'おんたけ弁当'],
    '制御文字' => ["\x00\x1Fおんたけ弁当\x7F", 'おんたけ弁当'],
    '混ぜたもの' => [" \u{3000}\u{200B}\tおんたけ弁当\u{00A0}\u{FEFF} ", 'おんたけ弁当'],
    '中の半角の空白' => [' おんたけ 弁当 ', 'おんたけ 弁当'],
    '中の全角の空白' => ['おんたけ　弁当', 'おんたけ　弁当'],
    '空' => ['', ''],
]);

it('空白の字だけなら空と見る（:dataset）', function (string $value): void {
    expect(JpText::isBlank($value))->toBeTrue()
        ->and(JpText::trim($value))->toBe('');
})->with([
    '空' => [''],
    '半角の空白' => ['   '],
    '全角の空白' => ['　　'],
    'タブと改行' => ["\t\r\n"],
    'NBSP' => ["\u{00A0}"],
    'ゼロ幅の空白' => ["\u{200B}"],
    'ゼロ幅の接合子' => ["\u{200D}"],
    'BOM' => ["\u{FEFF}"],
    '制御文字' => ["\x00\x7F"],
    '混ぜたもの' => [" \u{3000}\u{200B}\u{00A0}\t"],
]);

it('字が 1 つでもあれば空と見ない（:dataset）', function (string $value): void {
    expect(JpText::isBlank($value))->toBeFalse();
})->with([
    '1 字' => ['a'],
    '空白に挟まれた 1 字' => ['　あ　'],
    '0' => ['0'],
]);

it('正しくない UTF-8 は空と見る', function (): void {
    expect(JpText::trim("\xC3\x28おんたけ"))->toBe('')
        ->and(JpText::isBlank("\xFF"))->toBeTrue();
});
