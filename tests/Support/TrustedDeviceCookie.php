<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Auth\DeviceCookie;
use App\Auth\LoginGuard;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Models\TrustedDevice;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;

/**
 * 信じた端末を作り、その端末の cookie を返す（D-105）。パスワードで入れることを見るテストで、確認コードを飛ばすのに使う。
 * テストの要求は応答の cookie を次の要求へ運ばないので、$this->withCookies(TrustedDeviceCookie::for($account)) で渡す
 * （withCookies は値を暗号にして送る）。行は直に足す（監査の行を足さない。監査の数を見るテストを崩さない）。
 */
final class TrustedDeviceCookie
{
    /**
     * @return array<string, string> 端末の cookie の名前 => トークン
     */
    public static function for(KitchenAccount|Operator $account): array
    {
        $guard = LoginGuard::of($account);
        $token = Tokens::generate();
        $now = CarbonImmutable::now('UTC');

        $device = new TrustedDevice;
        $device->forceFill([
            $guard->deviceColumn() => $account->id,
            'token_hash' => app(Tokens::class)->hash($token),
            'last_used_at' => $now,
            'created_at' => $now,
        ]);
        $device->save();

        return [DeviceCookie::name($guard) => $token];
    }
}
