<?php

declare(strict_types=1);

use App\Support\Crypto\PiiCrypto;
use App\Support\Crypto\PiiDecryptFailed;
use App\Support\Crypto\PiiKeys;

// 暗号の往復と、戻せないときの扱いを確かめる。鍵はその場で作る。

function newPiiCrypto(): PiiCrypto
{
    return new PiiCrypto(PiiKeys::fromBase64(base64_encode(random_bytes(32)), base64_encode(random_bytes(32))));
}

/**
 * 暗号文の中身（Laravel の Encrypter の形・base64 の JSON）を開いて、1 つの値を書き換えて包み直す。
 */
function tamperPayload(string $ciphertext, string $field): string
{
    /** @var array<string, string> $payload */
    $payload = json_decode(base64_decode($ciphertext, true), true, flags: JSON_THROW_ON_ERROR);
    $value = $payload[$field];
    // 1 文字を別の base64 の文字に変える
    $payload[$field] = ($value[0] === 'A' ? 'B' : 'A').substr($value, 1);

    return base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));
}

it('暗号にして戻すと元に戻る（:dataset）', function (string $plaintext): void {
    $crypto = newPiiCrypto();

    expect($crypto->decrypt($crypto->encrypt($plaintext)))->toBe($plaintext);
})->with([
    '日本語' => ['山田 太郎'],
    '絵文字' => ['🍱 弁当'],
    '空文字' => [''],
    '長い文字列' => [str_repeat('現場の呼び名', 2000)],
    '電話' => ['+81-90-1234-5678'],
]);

it('同じ平文でも暗号文が毎回違い、どちらも元に戻る', function (): void {
    $crypto = newPiiCrypto();

    $first = $crypto->encrypt('山田 太郎');
    $second = $crypto->encrypt('山田 太郎');

    expect($first)->not->toBe($second);
    expect($crypto->decrypt($first))->toBe('山田 太郎');
    expect($crypto->decrypt($second))->toBe('山田 太郎');
});

it('暗号文に平文が含まれない', function (): void {
    $crypto = newPiiCrypto();
    $plaintext = 'yamada-taro-090-1234-5678';

    $ciphertext = $crypto->encrypt($plaintext);

    expect($ciphertext)->not->toContain($plaintext);
    expect((string) base64_decode($ciphertext, true))->not->toContain($plaintext);
});

it('別の鍵で戻すと PiiDecryptFailed で、メッセージに暗号文と平文が無い', function (): void {
    $plaintext = '山田 太郎';
    $ciphertext = newPiiCrypto()->encrypt($plaintext);

    try {
        newPiiCrypto()->decrypt($ciphertext);
        $this->fail('PiiDecryptFailed が投げられませんでした');
    } catch (PiiDecryptFailed $e) {
        expect($e->getMessage())->not->toContain($ciphertext);
        expect($e->getMessage())->not->toContain($plaintext);
        expect($e->getPrevious())->toBeNull();
    }
});

it('暗号文の :dataset を 1 文字変えると PiiDecryptFailed', function (string $field): void {
    $crypto = newPiiCrypto();
    $ciphertext = $crypto->encrypt('山田 太郎');

    expect(fn () => $crypto->decrypt(tamperPayload($ciphertext, $field)))
        ->toThrow(PiiDecryptFailed::class, 'PII の暗号文を戻せませんでした。');
})->with(['value', 'tag', 'iv']);

it('形の崩れた暗号文（:dataset）は PiiDecryptFailed で、メッセージに中身が無い', function (string $ciphertext): void {
    try {
        newPiiCrypto()->decrypt($ciphertext);
        $this->fail('PiiDecryptFailed が投げられませんでした');
    } catch (PiiDecryptFailed $e) {
        expect($e->getMessage())->toBe('PII の暗号文を戻せませんでした。');
    }
})->with([
    '空' => [''],
    'base64 でない' => ['これは暗号文ではない!!'],
    'JSON でない' => [base64_encode('not json')],
    '項目が足りない JSON' => [base64_encode('{"iv":"x"}')],
    'IV の長さが違う' => [base64_encode('{"iv":"AAAA","value":"AAAA","mac":"","tag":"AAAAAAAAAAAAAAAAAAAAAA=="}')],
]);

it('このクラスの暗号文は、暗号文の形と見る', function (): void {
    expect(PiiCrypto::appearsEncrypted(newPiiCrypto()->encrypt('山田 太郎')))->toBeTrue();
    expect(PiiCrypto::appearsEncrypted(newPiiCrypto()->encrypt('')))->toBeTrue();
});

it('暗号文でない値（:dataset）は、暗号文の形と見ない', function (mixed $value): void {
    expect(PiiCrypto::appearsEncrypted($value))->toBeFalse();
})->with([
    'null' => [null],
    '数' => [9012345678],
    '空' => [''],
    '平文' => ['山田 太郎'],
    'base64 でない' => ['これは暗号文ではない!!'],
    'JSON でない' => [base64_encode('not json')],
    '項目が足りない JSON' => [base64_encode('{"iv":"x"}')],
    'tag が無い（GCM でない）' => [base64_encode('{"iv":"a","value":"b","mac":"c"}')],
    'tag が空' => [base64_encode('{"iv":"a","value":"b","mac":"c","tag":""}')],
    '項目が文字列でない' => [base64_encode('{"iv":1,"value":"b","mac":"c","tag":"d"}')],
]);
