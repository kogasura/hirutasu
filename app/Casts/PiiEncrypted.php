<?php

declare(strict_types=1);

namespace App\Casts;

use App\Support\Crypto\PiiCrypto;
use App\Support\Crypto\PiiDecryptFailed;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

/**
 * PII を暗号文の列に置く cast（設計書 §7）。暗号は App\Support\Crypto\PiiCrypto に任せる。
 * 引数に暗号文の列の名前を渡すと、別の名前で読み書きできる（例: 'owner_name' => PiiEncrypted::class.':owner_name_enc'）。
 * 引数が無ければ、cast を付けた列そのものに暗号文を置く。
 * null は null のまま置く。暗号を戻せないときは PiiDecryptFailed をそのまま出す。
 *
 * @implements CastsAttributes<string|null, mixed>
 */
final class PiiEncrypted implements CastsAttributes
{
    public function __construct(private readonly ?string $column = null) {}

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws PiiDecryptFailed
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        $stored = $attributes[$this->column ?? $key] ?? null;

        if ($stored === null) {
            return null;
        }

        if (! is_string($stored)) {
            throw new LogicException('PII の暗号文が文字列ではありません。');
        }

        return app(PiiCrypto::class)->decrypt($stored);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        $column = $this->column ?? $key;

        if ($value === null) {
            return [$column => null];
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('PII は文字列か null で渡してください。');
        }

        return [$column => app(PiiCrypto::class)->encrypt($value)];
    }
}
