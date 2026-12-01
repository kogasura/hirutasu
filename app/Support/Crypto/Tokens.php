<?php

declare(strict_types=1);

namespace App\Support\Crypto;

/**
 * URL に載せるトークン（QR・完了画面・登録のリンク）。
 * DB には hash() の値だけを置き、トークンそのものは置かない。
 * QR は札に刷って手でも打つので、generateQr() の短い字（16 字）。ほかは generate() の 32 字。
 * 写真の publicKey も generate() で作るが、もともと公開の URL なので生のまま持つ（設計書 §9-9）。
 */
final class Tokens
{
    private const int RANDOM_BYTES = 24;

    /** QR のトークンの字（小文字と数字から、見分けにくい 0 o 1 l を除いた 32 種・1 字で 5 bit） */
    public const string QR_ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';

    /** QR のトークンの長さ（5 bit × 16 = 80 bit） */
    public const int QR_LENGTH = 16;

    /** QR のトークンの形（小文字にそろえた後に見る） */
    public const string QR_PATTERN = '/\A['.self::QR_ALPHABET.']{'.self::QR_LENGTH.'}\z/';

    public function __construct(private readonly PiiKeys $keys) {}

    /**
     * 24 byte の乱数を base64url にした 32 文字。
     */
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::RANDOM_BYTES)), '+/', '-_'), '=');
    }

    /**
     * QR のトークン。QR_ALPHABET から 1 字ずつ random_int で選んだ 16 文字（小文字と数字だけ）。
     * 字の数がちょうど 32 なので、どの字も同じ見込みで出る（偏らない）。
     */
    public static function generateQr(): string
    {
        $last = strlen(self::QR_ALPHABET) - 1;
        $token = '';

        for ($i = 0; $i < self::QR_LENGTH; $i++) {
            $token .= self::QR_ALPHABET[random_int(0, $last)];
        }

        return $token;
    }

    /**
     * QR のトークンを照合と数えの前にそろえる。小文字にして QR_PATTERN に合えば小文字にする（スマホが頭を大文字にする）。
     * 合わなければそのまま返す（16 字にする前に出した 32 字の base64url は大小を区別する）。形が正しいかは呼ぶ側が見る。
     */
    public static function normalizeQr(#[\SensitiveParameter] string $token): string
    {
        $lowered = strtolower($token);

        return preg_match(self::QR_PATTERN, $lowered) === 1 ? $lowered : $token;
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
