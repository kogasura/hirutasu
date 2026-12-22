<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Auth\LoginGuard;
use App\Domain\Auth\LoginCode;
use App\Mail\LoginCodeMail;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Support\Alert;
use App\Support\Crypto\Tokens;
use Carbon\CarbonImmutable;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use Throwable;

/**
 * 新しい端末の確認コード（D-102・設計書 §11-4 の 12・§11-5 の 8）。店のオーナーと運営者の両方。
 * パスワードが合ったが、まだ入っていない状態を「待ち」と呼び、guard ごとにセッションへ置く（login_code.<guard>）。
 * 待ちに置くのは、アカウントの id・（店は）ログインの版・パスワードのハッシュの印・乱数の id・暗号にしたコード・期限・送った時。
 * メールアドレスとコードの平文は置かない。
 *
 * - 1 つの待ちにコードは 1 つ。送り直しは同じコードを送る。ログインし直しても、生きた待ちがあれば使い直す。
 * - 期限は作ってから ttl_seconds。送り直しでもログインし直しでも延ばさない。
 * - 試した数・1 日のまちがい・1 時間の送りは cache（RateLimiter）で数える（セッションに持つと、並べて送ったときに後勝ちで上書きされる）。
 * - 1 日のまちがいの上限に届いたら、送らず、比べず、待ちを消す（コードを作る前・送り直す前・比べる前に見る）。
 * - メールは tx の外で sendNow で送る。送れなければ入れない（抜け道を作らない）。アラートは 10 分に 1 回まで。
 * - 数えは DB の tx の中で呼ばない（cache の置き場が database なので、戻すと数えも戻る）。
 * 時刻は PHP の UTC の今（CarbonImmutable）で決める（テストの travel が効く）。
 *
 * @phpstan-type Pending array{account_id: int, version: int|null, password_mark: string, challenge: string, code: string, expires_at: int, sent_at: int}
 */
final class LoginCodes
{
    /** 待ちのセッションの鍵の頭（後ろに guard の名前） */
    private const string SESSION_KEY = 'login_code.';

    /** 1 日のまちがいを数える間（秒） */
    private const int FAIL_WINDOW = 86400;

    /** 1 時間の送りを数える間（秒） */
    private const int SEND_WINDOW = 3600;

    /** 送れないときのアラートの間（秒） */
    private const int MAIL_ALERT_SECONDS = 600;

    public function __construct(private readonly Tokens $tokens) {}

    /**
     * 確認コードを聞くか（切る口・config の hirutasu.login_code.enabled）。
     */
    public static function enabled(): bool
    {
        return config()->boolean('hirutasu.login_code.enabled');
    }

    /**
     * 待ちのアカウントの id（route の数え login_code の鍵に使う）。待ちが無ければ null。
     */
    public static function pendingAccountId(Session $session, LoginGuard $guard): ?int
    {
        $id = $session->get(self::SESSION_KEY.$guard->value.'.account_id');

        return is_int($id) ? $id : null;
    }

    /** 生きた待ちがあるか */
    public function hasPending(Session $session, LoginGuard $guard): bool
    {
        return self::alive($session, $guard) !== null;
    }

    /** 待ちを消す（試した数などの数えは消さない） */
    public function cancel(Session $session, LoginGuard $guard): void
    {
        $session->forget(self::SESSION_KEY.$guard->value);
    }

    /**
     * パスワードが合った後（新しい端末）。生きた待ちを使い直すか、新しく作ってコードを送る。
     * 呼ぶ前にセッションの id を作り直しておく。
     */
    public function start(Session $session, KitchenAccount|Operator $account): LoginCodeResult
    {
        $guard = LoginGuard::of($account);

        if (self::locked($guard, $account->id)) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Limited;
        }

        $pending = self::alive($session, $guard);

        if ($pending !== null && $this->belongsTo($pending, $account)) {
            // 送り直しの間の中なら送らずに進む（コードの画面へ）
            return self::resendDue($pending) ? $this->sendAgain($session, $guard, $pending, $account) : LoginCodeResult::Sent;
        }

        $this->cancel($session, $guard);

        if (! self::countSend($guard, $account->id)) {
            return LoginCodeResult::Limited;
        }

        $code = LoginCode::generate();

        if (! self::send($account, $code)) {
            return LoginCodeResult::MailFailed;
        }

        $now = self::now();
        $session->put(self::SESSION_KEY.$guard->value, [
            'account_id' => $account->id,
            'version' => $account instanceof KitchenAccount ? $account->login_version : null,
            'password_mark' => $this->passwordMark($account),
            'challenge' => Tokens::generate(),
            'code' => Crypt::encryptString($code),
            'expires_at' => $now + config()->integer('hirutasu.login_code.ttl_seconds'),
            'sent_at' => $now,
        ]);

        return LoginCodeResult::Sent;
    }

    /**
     * 同じコードを送り直す。試した数と期限は引き継ぐ。
     */
    public function resend(Session $session, LoginGuard $guard): LoginCodeResult
    {
        $pending = self::alive($session, $guard);

        if ($pending === null) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Expired;
        }

        if (self::locked($guard, $pending['account_id'])) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Limited;
        }

        if (! self::resendDue($pending)) {
            return LoginCodeResult::TooSoon;
        }

        $account = $this->account($guard, $pending);

        if ($account === null) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Restart;
        }

        return $this->sendAgain($session, $guard, $pending, $account);
    }

    /**
     * 入れたコードを比べる。合えば待ちを消し、アカウント（provider で引き直した物）を返す。ログインはさせない。
     */
    public function verify(Session $session, LoginGuard $guard, #[\SensitiveParameter] string $input): KitchenAccount|Operator|LoginCodeResult
    {
        $pending = self::alive($session, $guard);

        if ($pending === null) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Expired;
        }

        if (self::locked($guard, $pending['account_id'])) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Limited;
        }

        // 比べる前に数える（cache の increment は原子的なので、並べて送っても上限を超えて比べない）
        $maxTries = config()->integer('hirutasu.login_code.max_tries');
        $tries = RateLimiter::hit('login_code_try:'.$pending['challenge'], config()->integer('hirutasu.login_code.ttl_seconds'));
        $account = $this->account($guard, $pending);
        $code = self::decryptCode($pending);

        if ($tries > $maxTries || $account === null || $code === null) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Restart;
        }

        if (! LoginCode::matches($code, $input)) {
            return $this->miss($session, $guard, $account->id, $tries >= $maxTries);
        }

        $this->cancel($session, $guard);

        return $account;
    }

    /**
     * 1 日のまちがいと 1 時間の送りの数えを消す（パスワードを決め直した後・盗まれて上限まで使われた持ち主が入れるように）。
     * tx の外で呼ぶ。
     */
    public function clearCounters(KitchenAccount|Operator $account): void
    {
        $guard = LoginGuard::of($account);

        RateLimiter::clear(self::failKey($guard, $account->id));
        RateLimiter::clear(self::sendKey($guard, $account->id));
    }

    /**
     * コードが違ったとき。1 日のまちがいを足し、上限に届いたら待ちを消す（届いた 1 回だけアラート）。
     * このコードで試せる数を使い切ったときも待ちを消す。
     */
    private function miss(Session $session, LoginGuard $guard, int $accountId, bool $lastTry): LoginCodeResult
    {
        $limit = config()->integer('hirutasu.login_code.fails_per_day');
        $fails = RateLimiter::hit(self::failKey($guard, $accountId), self::FAIL_WINDOW);

        if ($fails >= $limit) {
            $this->cancel($session, $guard);

            if ($fails === $limit) {
                // id だけを書く（メール・IP を入れない）
                Alert::send(
                    "ログインの確認コードのまちがいが上限に届きました（{$guard->label()} {$accountId}）",
                    "{$guard->label()} {$accountId} は、新しい端末の確認コードを 24 時間で {$limit} 回まちがえました。"
                    .'しばらくは、この人にコードを送らず、比べません。パスワードを決め直すと解けます。'
                    .'本人に心当たりが無ければ、パスワードを知られています。決め直してもらってください。',
                );
            }

            return LoginCodeResult::Limited;
        }

        if ($lastTry) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Restart;
        }

        return LoginCodeResult::Wrong;
    }

    /**
     * 待ちのコードを、もう一度送る（送りの上限を数えてから・上限なら待ちを消す）。送れたら送った時を書き直す。
     *
     * @param  Pending  $pending
     */
    private function sendAgain(Session $session, LoginGuard $guard, array $pending, KitchenAccount|Operator $account): LoginCodeResult
    {
        $code = self::decryptCode($pending);

        if ($code === null) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Restart;
        }

        // 上限なら待ちを消す（ログインの画面に断りを出し、案内の「パスワードを忘れた」へ進めるように・start と同じ）
        if (! self::countSend($guard, $account->id)) {
            $this->cancel($session, $guard);

            return LoginCodeResult::Limited;
        }

        if (! self::send($account, $code)) {
            return LoginCodeResult::MailFailed;
        }

        $session->put(self::SESSION_KEY.$guard->value, [...$pending, 'sent_at' => self::now()]);

        return LoginCodeResult::Sent;
    }

    /**
     * 待ちのアカウントを provider で引き直す（止めた・消したは引けない）。版とパスワードの印が待ちと違えば null。
     *
     * @param  Pending  $pending
     */
    private function account(LoginGuard $guard, array $pending): KitchenAccount|Operator|null
    {
        $auth = Auth::guard($guard->value);

        if (! $auth instanceof SessionGuard) {
            throw new LogicException('ログインの guard の形が違います。');
        }

        $account = $auth->getProvider()->retrieveById($pending['account_id']);

        if (! ($account instanceof KitchenAccount || $account instanceof Operator) || LoginGuard::of($account) !== $guard) {
            return null;
        }

        if ($account instanceof Operator && $account->password_set_at === null) {
            return null;
        }

        return $this->belongsTo($pending, $account) ? $account : null;
    }

    /**
     * 待ちが、このアカウントの物か（id・店の版・パスワードの印がそろう）。
     *
     * @param  Pending  $pending
     */
    private function belongsTo(array $pending, KitchenAccount|Operator $account): bool
    {
        return $pending['account_id'] === $account->id
            && $pending['version'] === ($account instanceof KitchenAccount ? $account->login_version : null)
            && hash_equals($pending['password_mark'], $this->passwordMark($account));
    }

    /** パスワードのハッシュの HMAC（待ちの間にパスワードが変わったら照らしで落とす） */
    private function passwordMark(KitchenAccount|Operator $account): string
    {
        return $this->tokens->hash($account->getAuthPassword());
    }

    /**
     * セッションの待ち。形が違う・期限が切れていれば null。
     *
     * @return Pending|null
     */
    private static function alive(Session $session, LoginGuard $guard): ?array
    {
        $value = $session->get(self::SESSION_KEY.$guard->value);
        $version = is_array($value) ? ($value['version'] ?? null) : null;

        if (! is_array($value)
            || ! is_int($value['account_id'] ?? null)
            || ! (is_int($version) || $version === null)
            || ! is_string($value['password_mark'] ?? null)
            || ! is_string($value['challenge'] ?? null)
            || ! is_string($value['code'] ?? null)
            || ! is_int($value['expires_at'] ?? null)
            || ! is_int($value['sent_at'] ?? null)) {
            return null;
        }

        if ($value['expires_at'] <= self::now()) {
            return null;
        }

        return [
            'account_id' => $value['account_id'],
            'version' => $version,
            'password_mark' => $value['password_mark'],
            'challenge' => $value['challenge'],
            'code' => $value['code'],
            'expires_at' => $value['expires_at'],
            'sent_at' => $value['sent_at'],
        ];
    }

    /**
     * @param  Pending  $pending
     */
    private static function decryptCode(array $pending): ?string
    {
        try {
            return Crypt::decryptString($pending['code']);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * 送り直してよいか（前に送ってから resend_seconds たった）。
     *
     * @param  Pending  $pending
     */
    private static function resendDue(array $pending): bool
    {
        return self::now() - $pending['sent_at'] >= config()->integer('hirutasu.login_code.resend_seconds');
    }

    /** 1 日のまちがいの上限に届いているか */
    private static function locked(LoginGuard $guard, int $accountId): bool
    {
        return RateLimiter::tooManyAttempts(self::failKey($guard, $accountId), config()->integer('hirutasu.login_code.fails_per_day'));
    }

    /**
     * 送る前に 1 通を数える（送れなかった分も数える・並べて送っても上限を超えない）。上限を超えたら false。
     */
    private static function countSend(LoginGuard $guard, int $accountId): bool
    {
        return RateLimiter::hit(self::sendKey($guard, $accountId), self::SEND_WINDOW)
            <= config()->integer('hirutasu.login_code.sends_per_hour');
    }

    /**
     * コードのメールを同期で送る。送れなければ false（ログに例外の種類だけ・アラートは 10 分に 1 回まで）。
     */
    private static function send(KitchenAccount|Operator $account, #[\SensitiveParameter] string $code): bool
    {
        $guard = LoginGuard::of($account);

        try {
            Mail::to($account->email)->sendNow(new LoginCodeMail($code, route($guard->forgotRoute())));

            return true;
        } catch (Throwable $e) {
            // 例外の文には宛先が入ることがあるので、種類だけを残す
            Log::critical('ログインの確認コードを送れませんでした。', ['guard' => $guard->value, 'exception' => $e::class]);

            if (Cache::add('login_code:mail_alert', true, self::MAIL_ALERT_SECONDS)) {
                Alert::send(
                    'ログインの確認コードを送れませんでした',
                    '新しい端末でログインしようとした人に、確認コードのメールを送れませんでした（この知らせは 10 分に 1 回まで）。'
                    .'その人は入れていません。メールの送り手（Resend）を確かめてください。'
                    .'直すのに時間が掛かるときは、docs/ops/login-code.md の手順で、承認を得てから確認コードを切ります。',
                );
            }

            return false;
        }
    }

    private static function failKey(LoginGuard $guard, int $accountId): string
    {
        return 'login_code_fail:'.$guard->value.':'.$accountId;
    }

    private static function sendKey(LoginGuard $guard, int $accountId): string
    {
        return 'login_code_send:'.$guard->value.':'.$accountId;
    }

    /** UTC の今（UNIX 秒） */
    private static function now(): int
    {
        return CarbonImmutable::now('UTC')->getTimestamp();
    }
}
