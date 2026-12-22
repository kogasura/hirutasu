<?php

declare(strict_types=1);

namespace App\Support;

use App\Auth\LoginGuard;
use App\Domain\Text\JpText;
use App\Services\Auth\LoginCodes;
use App\Support\Crypto\Tokens;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Normalizer;
use RuntimeException;

/**
 * レート制限の名前を決める（route に throttle:<名前> で付ける）。
 * 回数は config/hirutasu.php の rate_limits。超えたら 429。
 * トークンは route の引数 {token} から取り、Tokens::hash の HMAC にしてから数える。
 * QR のトークン（guest_qr）は、入口の照合（GuestAccess）と同じく Tokens::normalizeQr でそろえてから数える（大小を変えても同じ数え）。
 * メールは入力の email から取り、前後の空白を落とし、NFKC と小文字にそろえ、Tokens::hash の HMAC にしてから数える。
 * メールが空か文字列でない要求は、IP ごとに数える。
 */
final class RateLimits
{
    /** ログインを見分ける guard（先に見る順） */
    private const array GUARDS = ['kitchen', 'operator'];

    public static function define(): void
    {
        // QR トークンごと（menu・create）
        RateLimiter::for('guest_qr', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('guest_qr'))
            ->by(self::tokenKey($request, qr: true)));

        // 注文の作成の IP ごと（10 分）。ログインした要求も数える。429 の画面には、注文ができていないことを出す
        RateLimiter::for('order_create_ip', fn (Request $request): Limit => Limit::perMinutes(10, self::rateLimit('order_create_ip'))
            ->by((string) $request->ip())
            ->response(fn (Request $request, array $headers): Response => response()->view('errors.429', [
                'lead' => '注文はまだできていません。お金は動いていません。10 分ほど待ってから、もう一度注文してください。',
            ], 429, $headers)));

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

        // 一覧に出す小さい写真の配信の IP ごと
        RateLimiter::for('menu_thumb_ip', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('menu_thumb_ip'))
            ->by((string) $request->ip()));

        // 写真 1 枚（publicKey）ごと
        RateLimiter::for('menu_image_key', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('menu_image_key'))
            ->by(self::tokenKey($request)));

        // 写真の配信の全体で 1 つ（キーは名前だけ）
        RateLimiter::for('menu_image_global', fn (): Limit => Limit::perMinute(self::rateLimit('menu_image_global')));

        // ログイン（オーナー・運営者）のメールと IP の組ごと
        RateLimiter::for('login', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('login'))
            ->by(self::emailKey($request, withIp: true)));

        // ログイン（オーナー・運営者で 1 つ）の IP ごと。anon_ip と違い、ログインした要求も数える
        RateLimiter::for('login_ip', fn (Request $request): Limit => Limit::perMinute(self::rateLimit('login_ip'))
            ->by((string) $request->ip()));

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

        // 確認コードの POST（入れる・送り直す）の、待ちのアカウントごと。待ちが無ければ IP ごと（D-105）
        RateLimiter::for('login_code', function (Request $request): Limit {
            $guard = LoginGuard::fromRequest($request);
            $id = LoginCodes::pendingAccountId($request->session(), $guard);

            return Limit::perMinute(self::rateLimit('login_code'))
                ->by($id === null ? 'none|'.$request->ip() : $guard->value.'|'.$id);
        });
    }

    /**
     * その名前の回数（1 分・10 分・1 時間のどれかあたり）。要求のたびに config から読む。
     */
    private static function rateLimit(string $name): int
    {
        return config()->integer("hirutasu.rate_limits.{$name}");
    }

    /**
     * route の引数 {token} の HMAC。生のトークンを cache に置かない。
     * $qr のときは Tokens::normalizeQr でそろえてから（完了画面と写真のトークンは大小を区別するので、そろえない）。
     */
    private static function tokenKey(Request $request, bool $qr = false): string
    {
        $token = $request->route('token');

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('このレート制限には route の引数 {token} が要ります。');
        }

        return app(Tokens::class)->hash($qr ? Tokens::normalizeQr($token) : $token);
    }

    /**
     * 入力の email から作る数えの鍵。生のメールを cache に置かない。
     * これで数える POST（ログイン・登録・再設定・運営者のリンク）のメールは、どれも FormRequest で ASCII の見える字だけに絞る。
     * DB の照合が同じと見る別の字（ō など）は、別の鍵で数えるが、そこで断るので数えを避けられない。ここは鍵をそろえるだけ。
     * 前後の空白を JpText::trim で落とし、NFKC で全角の英字を半角にし、小文字にしてから HMAC にする。
     * NFKC には intl の Normalizer を使う。intl は本番（設計書 C-2）と Docker の入れ物にある。
     * 無いときは、ここでクラスが見つからずに落ちる（黙って、そろえずに数えることはしない）。
     * メールが空か文字列でないときは 'none|'.IP にする（空で送るだけで、全員の数えを使い切られないように）。
     * $withIp のときは、メールの HMAC の後ろに '|'.IP を付ける（login はメールと IP の組で数える）。
     */
    private static function emailKey(Request $request, bool $withIp = false): string
    {
        $email = $request->input('email');
        $ip = (string) $request->ip();
        $normalized = is_string($email) ? self::normalizeEmail($email) : '';

        if ($normalized === '') {
            return 'none|'.$ip;
        }

        $hmac = app(Tokens::class)->hash($normalized);

        return $withIp ? $hmac.'|'.$ip : $hmac;
    }

    /**
     * 前後の空白を落とし、NFKC と小文字にそろえる。そろえられない字のときは空を返す。
     */
    private static function normalizeEmail(string $email): string
    {
        $normalized = Normalizer::normalize(JpText::trim($email), Normalizer::FORM_KC);

        return is_string($normalized) ? mb_strtolower($normalized, 'UTF-8') : '';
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
