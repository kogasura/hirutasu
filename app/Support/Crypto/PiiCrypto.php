<?php

declare(strict_types=1);

namespace App\Support\Crypto;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;

/**
 * PII（呼び名・オーナーの氏名と電話）の暗号（AES-256-GCM）。
 * 鍵は PII 専用（PII_ENCRYPTION_KEY・APP_KEY と別）。
 * 同じ平文でも、暗号文は毎回違う（IV が毎回違う）。
 */
final class PiiCrypto
{
    private readonly Encrypter $encrypter;

    public function __construct(PiiKeys $keys)
    {
        $this->encrypter = new Encrypter($keys->encryptionKey(), 'aes-256-gcm');
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        return $this->encrypter->encryptString($plaintext);
    }

    /**
     * このクラスが作る暗号文の形か（Laravel の Encrypter の payload に、GCM の tag があるもの）。
     * 形だけを見る。鍵で戻せるかは見ない。
     */
    public static function appearsEncrypted(mixed $value): bool
    {
        if (! is_string($value) || ! Encrypter::appearsEncrypted($value)) {
            return false;
        }

        $payload = json_decode((string) base64_decode($value, true), true);

        return is_array($payload)
            && is_string($payload['iv'])
            && is_string($payload['value'])
            && is_string($payload['mac'])
            && is_string($payload['tag'] ?? null)
            && $payload['tag'] !== '';
    }

    /**
     * @throws PiiDecryptFailed
     */
    public function decrypt(#[\SensitiveParameter] string $ciphertext): string
    {
        try {
            return $this->encrypter->decryptString($ciphertext);
        } catch (DecryptException) {
            // 元の例外はつながない（その中の記録に暗号文が残るため）
            throw new PiiDecryptFailed('PII の暗号文を戻せませんでした。');
        }
    }
}
