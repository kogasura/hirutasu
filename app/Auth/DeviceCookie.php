<?php

declare(strict_types=1);

namespace App\Auth;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * 信じた端末の cookie（設計書 §10-5・D-105）。名前・作る・読むをここにまとめる。
 * 中身は乱数のトークン（Tokens::generate）。DB はその HMAC だけを持つ（App\Services\Auth\TrustedDevices）。
 * 値は Laravel の EncryptCookies が暗号にする（除外に入れない）。
 * 「ログインしたまま」の cookie（remember）とは別の物。ログアウトしても消さない（ログアウトのたびにコードを聞かないため）。
 * guard ごとに別の名前にする（同じブラウザで店と運営の両方を使っても混ぜない）。
 * session.secure が true（本番）のときは名前の頭に __Host- を付ける（Path は /・Domain なし・Secure）。
 */
final class DeviceCookie
{
    /** @return non-empty-string */
    public static function name(LoginGuard $guard): string
    {
        return (self::secure() ? '__Host-' : '').$guard->deviceCookie();
    }

    /**
     * 端末の cookie。期限は信じた端末の日数（hirutasu.login_code.device_days）。
     */
    public static function make(LoginGuard $guard, #[\SensitiveParameter] string $token): Cookie
    {
        return cookie(
            self::name($guard),
            $token,
            config()->integer('hirutasu.login_code.device_days') * 24 * 60,
            '/',
            null,
            self::secure(),
            true,
            false,
            'lax',
        );
    }

    /**
     * 要求の端末の cookie のトークン。無いか空なら null。
     */
    public static function read(Request $request, LoginGuard $guard): ?string
    {
        $value = $request->cookies->get(self::name($guard));

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** セッションの cookie と同じく Secure にするか（手元の http では付けない） */
    private static function secure(): bool
    {
        return config('session.secure') === true;
    }
}
