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
