<?php

declare(strict_types=1);

use App\Support\Crypto\PiiKeys;
use App\Support\Crypto\Tokens;

// トークンの形とハッシュを確かめる。アプリは起こさない（container から引くのは tests/Feature で見る）。

it('generate は base64url の 32 文字', function (): void {
    expect(Tokens::generate())->toMatch('/\A[A-Za-z0-9_-]{32}\z/');
});

it('generate を 100 回作って重ならない', function (): void {
    $tokens = array_map(fn (): string => Tokens::generate(), range(1, 100));

    expect(array_unique($tokens))->toHaveCount(100);
});

it('QR の字は、小文字と数字から 0 o 1 l を除いた 32 種（1 字で 5 bit）', function (): void {
    $expected = array_values(array_diff([...range('a', 'z'), ...range('0', '9')], ['0', 'o', '1', 'l']));
    $alphabet = str_split(Tokens::QR_ALPHABET);

    expect($alphabet)->toHaveCount(32)
        ->and(array_unique($alphabet))->toHaveCount(32)
        ->and($alphabet)->toEqualCanonicalizing($expected)
        ->and(Tokens::QR_LENGTH)->toBe(16);
});

it('generateQr は QR の字だけの 16 文字（大文字・記号・0 o 1 l を含まない）', function (): void {
    foreach (range(1, 200) as $_) {
        expect(Tokens::generateQr())->toMatch('/\A[a-km-np-z2-9]{16}\z/');
    }
});

it('generateQr は 32 種の字を全部使い、1,000 回作って重ならない', function (): void {
    $tokens = array_map(fn (): string => Tokens::generateQr(), range(1, 1000));

    // 16,000 字で 32 種のどれかが出ない見込みは 32 × (31/32)^16000 ≒ 0
    expect(array_values(array_unique(str_split(implode('', $tokens)))))->toEqualCanonicalizing(str_split(Tokens::QR_ALPHABET))
        ->and(array_unique($tokens))->toHaveCount(1000);
});

it('hash は決まった鍵と入力で決まった hex 64 文字になる（ハッシュの鍵で作る）', function (): void {
    $tokens = new Tokens(PiiKeys::fromBase64(base64_encode(str_repeat('a', 32)), base64_encode(str_repeat('b', 32))));

    $hash = $tokens->hash('token-1');

    expect($hash)->toBe(hash_hmac('sha256', 'token-1', str_repeat('b', 32)));
    expect($hash)->toMatch('/\A[0-9a-f]{64}\z/');
    expect($hash)->not->toBe(hash_hmac('sha256', 'token-1', str_repeat('a', 32)));
});

it('hash は違う入力なら違う・正規化しない', function (): void {
    $tokens = new Tokens(PiiKeys::fromBase64(base64_encode(random_bytes(32)), base64_encode(random_bytes(32))));

    expect($tokens->hash('code-1'))->not->toBe($tokens->hash('code-2'));
    expect($tokens->hash('Code '))->not->toBe($tokens->hash('code'));
});

it('hash は同じ鍵と同じ入力なら何度でも同じ・違う鍵なら違う', function (): void {
    $first = new Tokens(PiiKeys::fromBase64(base64_encode(str_repeat('a', 32)), base64_encode(str_repeat('b', 32))));
    $sameKeys = new Tokens(PiiKeys::fromBase64(base64_encode(str_repeat('a', 32)), base64_encode(str_repeat('b', 32))));
    $otherIndexKey = new Tokens(PiiKeys::fromBase64(base64_encode(str_repeat('a', 32)), base64_encode(str_repeat('c', 32))));

    expect($first->hash('token-1'))->toBe($first->hash('token-1'));
    expect($sameKeys->hash('token-1'))->toBe($first->hash('token-1'));
    expect($otherIndexKey->hash('token-1'))->not->toBe($first->hash('token-1'));
});
