<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Crypto\Tokens;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * レート制限の名前を決める（route に throttle:<名前> で付ける）。
 * 回数は config/hirutasu.php の rate_limits。超えたら 429。
 * トークンは route の引数 {token} から取り、Tokens::hash の HMAC にしてから数える。
 */
final class RateLimits
{
    public static function define(): void
    {
        // QR トークンごと（menu・create）
        RateLimiter::for('guest_qr', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('guest_qr'))
            ->by(self::tokenKey($request)));

        // 完了画面のトークンごと（status・cancel）
        RateLimiter::for('guest_order', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('guest_order'))
            ->by(self::tokenKey($request)));

        // ログインしていない要求の IP ごと。ログインした要求は数えない（user が数える）
        RateLimiter::for('anon_ip', fn (Request $request): Limit|Unlimited => $request->user() !== null
            ? Limit::none()
            : Limit::perMinute(self::rateLimit('anon_ip'))->by((string) $request->ip()));

        // ログインした要求のユーザーごと。ログインしていない要求は数えない（anon_ip が数える）
        // M1 で guard（kitchen・operator）を足したら、guard ごとに分けて数える形に直す
        RateLimiter::for('user', function (Request $request): Limit|Unlimited {
            $user = $request->user();

            return $user === null
                ? Limit::none()
                : Limit::perMinute(self::rateLimit('user'))->by(self::userKey($user));
        });

        // 写真の配信の IP ごと
        RateLimiter::for('menu_image_ip', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('menu_image_ip'))
            ->by((string) $request->ip()));

        // 写真 1 枚（publicKey）ごと
        RateLimiter::for('menu_image_key', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('menu_image_key'))
            ->by(self::tokenKey($request)));

        // 写真の配信の全体で 1 つ（キーは名前だけ）
        RateLimiter::for('menu_image_global', fn (): Limit => Limit::perMinute(self::rateLimit('menu_image_global')));
    }

    /**
     * 1 分あたりの回数。要求のたびに config から読む。
     */
    private static function rateLimit(string $name): int
    {
        return config()->integer("hirutasu.rate_limits.{$name}");
    }

    /**
     * route の引数 {token} の HMAC。生のトークンを cache に置かない。
     */
    private static function tokenKey(Request $request): string
    {
        $token = $request->route('token');

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('このレート制限には route の引数 {token} が要ります。');
        }

        return app(Tokens::class)->hash($token);
    }

    /**
     * ログインした人のキー。違う種類のログイン（モデル）で id が重なっても混ぜない。
     */
    private static function userKey(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        if (! (is_int($id) || is_string($id))) {
            throw new RuntimeException('ログインした人の id が取れません。');
        }

        return $user::class.'|'.$id;
    }
}
