<?php

declare(strict_types=1);

use App\Domain\Text\JpText;

// 字の前後の空白の落とし方（\s・\p{Z}・\p{Cf}・\p{Cc}）を確かめる。

it('前後の空白を落とし、中の空白は残す（:dataset）', function (string $value, string $expected): void {
    expect(JpText::trim($value))->toBe($expected);
})->with([
    '混ぜたもの' => [" \u{3000}\u{200B}\tおんたけ弁当\u{00A0}\u{FEFF} ", 'おんたけ弁当'],
    '中の全角の空白' => ['おんたけ　弁当', 'おんたけ　弁当'],
]);

it('空白の字だけなら空と見る（:dataset）', function (string $value): void {
    expect(JpText::isBlank($value))->toBeTrue()
        ->and(JpText::trim($value))->toBe('');
})->with([
    'ゼロ幅の接合子' => ["\u{200D}"],
    '混ぜたもの' => [" \u{3000}\u{200B}\u{00A0}\t"],
]);

it('字が 1 つでもあれば空と見ない（:dataset）', function (string $value): void {
    expect(JpText::isBlank($value))->toBeFalse();
})->with([
    '0' => ['0'],
]);

it('正しくない UTF-8 は空と見る', function (): void {
    expect(JpText::trim("\xC3\x28おんたけ"))->toBe('')
        ->and(JpText::isBlank("\xFF"))->toBeTrue();
});
