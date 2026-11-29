<?php

declare(strict_types=1);

use App\Support\Crypto\InvalidPiiKey;
use App\Support\Crypto\PiiKeys;
use Illuminate\Config\Repository;

// 鍵を読む所だけを確かめる。アプリも DB も起こさない。

it('base64 の 32 byte の鍵 2 つから作れて、生の 32 byte を返す', function (): void {
    $encryption = random_bytes(32);
    $index = random_bytes(32);

    $keys = PiiKeys::fromBase64(base64_encode($encryption), base64_encode($index));

    expect($keys->encryptionKey())->toBe($encryption);
    expect($keys->indexKey())->toBe($index);
});

it(':dataset の鍵が :dataset なら InvalidPiiKey で、メッセージにキー名があり鍵の値が無い', function (?string $value, string $name): void {
    $good = base64_encode(random_bytes(32));
    $other = $name === 'PII_ENCRYPTION_KEY' ? 'PII_INDEX_KEY' : 'PII_ENCRYPTION_KEY';

    try {
        $name === 'PII_ENCRYPTION_KEY' ? PiiKeys::fromBase64($value, $good) : PiiKeys::fromBase64($good, $value);
        $this->fail('InvalidPiiKey が投げられませんでした');
    } catch (InvalidPiiKey $e) {
        expect($e->getMessage())->toContain($name);
        expect($e->getMessage())->not->toContain($other);
        if ($value !== null && $value !== '') {
            expect($e->getMessage())->not->toContain($value);
        }
        expect($e->getMessage())->not->toContain($good);
    }
})->with('壊れた鍵')->with(['PII_ENCRYPTION_KEY', 'PII_INDEX_KEY']);

dataset('壊れた鍵', function (): array {
    return [
        '空' => [''],
        'null' => [null],
        '31 byte' => [base64_encode(random_bytes(31))],
        '33 byte' => [base64_encode(random_bytes(33))],
        'base64 でない' => ['これは鍵ではない!!'],
        "'base64:' 付き" => ['base64:'.base64_encode(random_bytes(32))],
    ];
});

it('2 つの鍵が同じなら InvalidPiiKey で、メッセージに鍵の値が無い', function (): void {
    $same = base64_encode(random_bytes(32));

    try {
        PiiKeys::fromBase64($same, $same);
        $this->fail('InvalidPiiKey が投げられませんでした');
    } catch (InvalidPiiKey $e) {
        expect($e->getMessage())->toContain('PII_ENCRYPTION_KEY');
        expect($e->getMessage())->toContain('PII_INDEX_KEY');
        expect($e->getMessage())->not->toContain($same);
    }
});

it(':dataset の hirutasu.pii から作れる', function (Closure $wrap): void {
    $encryption = random_bytes(32);
    $index = random_bytes(32);

    $keys = PiiKeys::fromConfig($wrap([
        'encryption_key' => base64_encode($encryption),
        'index_key' => base64_encode($index),
    ]));

    expect($keys->encryptionKey())->toBe($encryption);
    expect($keys->indexKey())->toBe($index);
})->with([
    'Repository' => [fn (array $pii): Repository => new Repository(['hirutasu' => ['pii' => $pii]])],
    '配列' => [fn (array $pii): array => $pii],
]);

it('config に PII の鍵が無ければ InvalidPiiKey', function (): void {
    expect(fn () => PiiKeys::fromConfig(new Repository([])))
        ->toThrow(InvalidPiiKey::class, 'PII_ENCRYPTION_KEY が空です');
});

it('config の鍵が文字列でない（env の true など）なら InvalidPiiKey', function (): void {
    expect(fn () => PiiKeys::fromConfig([
        'encryption_key' => base64_encode(random_bytes(32)),
        'index_key' => true,
    ]))->toThrow(InvalidPiiKey::class, 'PII_INDEX_KEY が文字列ではありません');
});

it('var_dump や print_r に鍵を出さない', function (): void {
    $encryption = random_bytes(32);
    $index = random_bytes(32);
    $keys = PiiKeys::fromBase64(base64_encode($encryption), base64_encode($index));

    $printed = print_r($keys, true);

    expect($printed)->not->toContain($encryption);
    expect($printed)->not->toContain($index);
});
