<?php

declare(strict_types=1);

use App\Support\Crypto\PiiCrypto;
use App\Support\Crypto\PiiKeys;
use App\Support\Crypto\Tokens;

it('container から PiiKeys・PiiCrypto・Tokens が 1 つずつ引け、phpunit.xml の鍵で動く', function (): void {
    $keys = app(PiiKeys::class);
    $crypto = app(PiiCrypto::class);
    $tokens = app(Tokens::class);

    expect(app(PiiKeys::class))->toBe($keys);
    expect(app(PiiCrypto::class))->toBe($crypto);
    expect(app(Tokens::class))->toBe($tokens);

    expect($crypto->decrypt($crypto->encrypt('山田 太郎')))->toBe('山田 太郎');
    expect($keys->encryptionKey())->toBe(str_repeat('a', 32));
    expect($tokens->hash('token-1'))->toBe(hash_hmac('sha256', 'token-1', str_repeat('b', 32)));
});
