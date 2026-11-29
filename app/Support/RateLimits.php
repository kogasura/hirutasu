<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Text\JpText;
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
 * メールは入力の email から取り、前後の空白を落として小文字にし、Tokens::hash の HMAC にしてから数える。
 */
final class RateLimits
{
    /** ログインを見分ける guard（先に見る順） */
    private const array GUARDS = ['kitchen', 'operator'];

    public static function define(): void
    {
        // QR トークンごと（menu・create）
        RateLimiter::for('guest_qr', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('guest_qr'))
            ->by(self::tokenKey($request)));

        // 完了画面のトークンごと（status・cancel）
        RateLimiter::for('guest_order', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('guest_order'))
            ->by(self::tokenKey($request)));

        // どちらの guard にもログインしていない要求の IP ごと。ログインした要求は数えない（user が数える）
        RateLimiter::for('anon_ip', fn (Request $request): Limit|Unlimited => self::userKey($request) !== null
            ? Limit::none()
            : Limit::perMinute(self::rateLimit('anon_ip'))->by((string) $request->ip()));

        // ログインした要求の guard とユーザーごと。ログインしていない要求は数えない（anon_ip が数える）
        RateLimiter::for('user', function (Request $request): Limit|Unlimited {
            $key = self::userKey($request);

            return $key === null
                ? Limit::none()
                : Limit::perMinute(self::rateLimit('user'))->by($key);
        });

        // 写真の配信の IP ごと
        RateLimiter::for('menu_image_ip', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('menu_image_ip'))
            ->by((string) $request->ip()));

        // 写真 1 枚（publicKey）ごと
        RateLimiter::for('menu_image_key', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('menu_image_key'))
            ->by(self::tokenKey($request)));

        // 写真の配信の全体で 1 つ（キーは名前だけ）
        RateLimiter::for('menu_image_global', fn (): Limit => Limit::perMinute(self::rateLimit('menu_image_global')));

        // ログイン（オーナー・運営者）のメールと IP の組ごと
        RateLimiter::for('login', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('login'))
            ->by(self::emailKey($request).'|'.$request->ip()));

        // 登録の IP ごと（1 時間）
        RateLimiter::for('signup_ip', fn (Request $request): Limit => Limit::perHour(self::rateLimit('signup_ip'))
            ->by((string) $request->ip()));

        // 登録のメールごと（1 時間）
        RateLimiter::for('signup_email', fn (Request $request): Limit => Limit::perHour(self::rateLimit('signup_email'))
            ->by(self::emailKey($request)));

        // 登録の全体で 1 つ（1 時間・キーは名前だけ）
        RateLimiter::for('signup_global', fn (): Limit => Limit::perHour(self::rateLimit('signup_global')));

        // パスワードの再設定のメールごと（1 時間）
        RateLimiter::for('password_email', fn (Request $request): Limit => Limit::perHour(self::rateLimit('password_email'))
            ->by(self::emailKey($request)));

        // パスワードの再設定の IP ごと（1 時間）
        RateLimiter::for('password_ip', fn (Request $request): Limit => Limit::perHour(self::rateLimit('password_ip'))
            ->by((string) $request->ip()));
    }

    /**
     * その名前の回数（1 分か 1 時間あたり）。要求のたびに config から読む。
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
     * 入力の email の HMAC。生のメールを cache に置かない。
     * 前後の空白を JpText::trim で落とし、小文字にしてから作る（大小と空白の違いで数えを分けない）。
     * email が無い・文字列でないときは空のメールとして数える（そういう要求どうしで 1 つの数えを分ける）。
     */
    private static function emailKey(Request $request): string
    {
        $email = $request->input('email');
        $normalized = is_string($email) ? mb_strtolower(JpText::trim($email), 'UTF-8') : '';

        return app(Tokens::class)->hash($normalized);
    }

    /**
     * ログインした人のキー（guard の名前と id）。どちらの guard にもログインしていなければ null。
     * オーナーと運営者で id が重なっても混ぜない。
     */
    private static function userKey(Request $request): ?string
    {
        foreach (self::GUARDS as $guard) {
            $user = $request->user($guard);

            if ($user instanceof Authenticatable) {
                return $guard.'|'.self::userId($user);
            }
        }

        return null;
    }

    private static function userId(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        if (! (is_int($id) || is_string($id))) {
            throw new RuntimeException('ログインした人の id が取れません。');
        }

        return (string) $id;
    }
}
