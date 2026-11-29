<?php

declare(strict_types=1);

namespace App\Support\Crypto;

use Illuminate\Contracts\Config\Repository;

/**
 * PII の暗号の鍵と、トークンのハッシュの鍵（どちらも生の 32 byte）。
 * 2 つは必ず別の鍵にする（ハッシュの鍵が漏れても、暗号は戻せないようにするため）。
 */
final readonly class PiiKeys
{
    private const int KEY_BYTES = 32;

    private function __construct(
        #[\SensitiveParameter] private string $encryptionKey,
        #[\SensitiveParameter] private string $indexKey,
    ) {}

    /**
     * env の base64 の値から作る。'base64:' の前置きは受けない。
     *
     * @throws InvalidPiiKey
     */
    public static function fromBase64(
        #[\SensitiveParameter] ?string $encryptionKey,
        #[\SensitiveParameter] ?string $indexKey,
    ): self {
        $encryption = self::decode($encryptionKey, 'PII_ENCRYPTION_KEY');
        $index = self::decode($indexKey, 'PII_INDEX_KEY');

        if (hash_equals($encryption, $index)) {
            throw new InvalidPiiKey('PII_ENCRYPTION_KEY と PII_INDEX_KEY が同じです。別の鍵にしてください。');
        }

        return new self($encryption, $index);
    }

    /**
     * config('hirutasu.pii') から作る。配列なら、その hirutasu.pii の配列として読む。
     *
     * @param  Repository|array<mixed>  $config
     *
     * @throws InvalidPiiKey
     */
    public static function fromConfig(#[\SensitiveParameter] Repository|array $config): self
    {
        $pii = $config instanceof Repository ? $config->get('hirutasu.pii') : $config;
        $pii = is_array($pii) ? $pii : [];

        return self::fromBase64(
            self::stringOrNull($pii['encryption_key'] ?? null, 'PII_ENCRYPTION_KEY'),
            self::stringOrNull($pii['index_key'] ?? null, 'PII_INDEX_KEY'),
        );
    }

    public function encryptionKey(): string
    {
        return $this->encryptionKey;
    }

    public function indexKey(): string
    {
        return $this->indexKey;
    }

    /**
     * var_dump や print_r に鍵を出さない。
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['encryptionKey' => '[隠した]', 'indexKey' => '[隠した]'];
    }

    /**
     * @throws InvalidPiiKey
     */
    private static function decode(#[\SensitiveParameter] ?string $value, string $name): string
    {
        if ($value === null || $value === '') {
            throw new InvalidPiiKey("{$name} が空です。base64 の 32 byte の鍵を入れてください。");
        }

        $key = base64_decode($value, true);

        if ($key === false) {
            throw new InvalidPiiKey("{$name} が base64 ではありません。'base64:' の前置きは付けないでください。");
        }

        $length = strlen($key);

        if ($length !== self::KEY_BYTES) {
            throw new InvalidPiiKey("{$name} の長さが {$length} byte です。32 byte の鍵を入れてください。");
        }

        return $key;
    }

    /**
     * env() は 'true' や 'null' を bool や null に変えるので、文字列でない値はここで断る。
     *
     * @throws InvalidPiiKey
     */
    private static function stringOrNull(#[\SensitiveParameter] mixed $value, string $name): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        throw new InvalidPiiKey("{$name} が文字列ではありません（true・false・null などの言葉を入れていないか確かめてください）。");
    }
}
