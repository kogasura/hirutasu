<?php

declare(strict_types=1);

namespace App\Support\Crypto;

/**
 * URL に載せるトークン（QR・完了画面・登録のリンク）。
 * DB には hash() の値だけを置き、トークンそのものは置かない。
 * 写真の publicKey も generate() で作るが、もともと公開の URL なので生のまま持つ（設計書 §9-9）。
 */
final class Tokens
{
    private const int RANDOM_BYTES = 24;

    public function __construct(private readonly PiiKeys $keys) {}

    /**
     * 24 byte の乱数を base64url にした 32 文字。
     */
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::RANDOM_BYTES)), '+/', '-_'), '=');
    }

    /**
     * ハッシュの鍵（PII_INDEX_KEY）で作る HMAC-SHA256 の hex 64 文字。
     * 正規化しない（完全に一致したときだけ同じ値になる）。
     */
    public function hash(#[\SensitiveParameter] string $token): string
    {
        return hash_hmac('sha256', $token, $this->keys->indexKey());
    }
}
