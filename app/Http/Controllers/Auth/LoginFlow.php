<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\DeviceCookie;
use App\Auth\LoginGuard;
use App\Models\KitchenAccount;
use App\Models\Operator;
use App\Services\Auth\LoginCodeResult;
use App\Services\Auth\LoginCodes;
use App\Services\Auth\TrustedDevices;
use Carbon\CarbonImmutable;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use LogicException;

/**
 * パスワードで入る流れ（店のオーナー・運営者）の共通の部分（D-102）。
 * パスワードが合っても、知らない端末なら確認コードを聞き、合うまで入れない。
 * コードを聞かずに入れるのは、切る口が切ってある・信じた端末の cookie が当たる、のときだけ
 * （メールのリンクの後に端末を信じるのは trustDevice）。
 */
final class LoginFlow
{
    public function __construct(
        private readonly LoginCodes $codes,
        private readonly TrustedDevices $devices,
    ) {}

    /**
     * メールとパスワードを確かめる。合えば利用者、違えば null（ログインはしない）。
     * validate はメールが無いときもパスワードが違うときと同じだけ待つ（本体の Timebox）。
     * attempt と同じく、要ればパスワードを作り直す（rehash_on_login）。
     *
     * @param  array<int|string, mixed>  $credentials
     */
    public function check(LoginGuard $guard, #[\SensitiveParameter] array $credentials): KitchenAccount|Operator|null
    {
        $auth = self::guard($guard);

        if (! $auth->validate($credentials)) {
            return null;
        }

        $account = $auth->getLastAttempted();

        if (! ($account instanceof KitchenAccount || $account instanceof Operator) || LoginGuard::of($account) !== $guard) {
            throw new LogicException('ログインの guard の利用者の形が違います。');
        }

        if (config('hashing.rehash_on_login', true) !== false) {
            $auth->getProvider()->rehashPasswordIfRequired($account, $credentials);
        }

        return $account;
    }

    /**
     * パスワードが合った後。セッションの id を作り直し、切る口・信じた端末なら入れる。知らない端末ならコードを送る。
     *
     * @param  string  $email  ログインの画面へ戻すときに欄へ戻すメール
     */
    public function afterPassword(Request $request, KitchenAccount|Operator $account, string $email): RedirectResponse
    {
        $guard = LoginGuard::of($account);
        $session = $request->session();

        // セッションの固定を防ぐ（待ちを置く・使い直す前に作り直す）
        $session->regenerate();

        if (! LoginCodes::enabled()) {
            return $this->signIn($request, $account);
        }

        $token = DeviceCookie::read($request, $guard);
        $device = $token === null ? null : $this->devices->find($account, $token);

        if ($token !== null && $device !== null) {
            $response = $this->signIn($request, $account);

            // 1 日に 1 回まで、端末の期限（行と cookie）を延ばす
            return $this->devices->touch($device) ? $response->withCookie(DeviceCookie::make($guard, $token)) : $response;
        }

        return $this->respond($session, $guard, $this->codes->start($session, $account), $email);
    }

    /**
     * 入れる。待ちを消し、ログインさせ（セッションの id を作り直す）、last_login_at を書き、入った後の画面へ。
     */
    public function signIn(Request $request, KitchenAccount|Operator $account): RedirectResponse
    {
        $guard = LoginGuard::of($account);

        $this->codes->cancel($request->session(), $guard);
        self::guard($guard)->login($account, $guard->remember());

        // 状態の列ではない（StateWrites は要らない）
        $account->forceFill(['last_login_at' => CarbonImmutable::now('UTC')]);
        $account->save();

        return redirect()->route($guard->homeRoute());
    }

    /**
     * この端末を信じ、端末の cookie を返事に足す（コードが合った・メールのリンクで本人と分かった）。
     * 信じなかった（間に止められたなど）ときは、返事をそのまま返す。
     *
     * @param  string  $via  TrustedDevices::VIA_* のどれか
     */
    public function trustDevice(RedirectResponse $response, KitchenAccount|Operator $account, string $via): RedirectResponse
    {
        $token = $this->devices->trust($account, $via);

        return $token === null ? $response : $response->withCookie(DeviceCookie::make(LoginGuard::of($account), $token));
    }

    /**
     * 確認コードの流れの結果を返事にする。待ちが生きていればコードの画面、消えていればログインの画面へ。
     *
     * @param  string|null  $email  ログインの画面へ戻すときに欄へ戻すメール（コードの画面から戻すときは持たない）
     * @param  string|null  $notice  コードの画面に出す知らせ（送り直した）
     */
    public function respond(Session $session, LoginGuard $guard, LoginCodeResult $result, ?string $email = null, ?string $notice = null): RedirectResponse
    {
        $message = $result->message();

        if ($this->codes->hasPending($session, $guard)) {
            $redirect = redirect()->route($guard->codeRoute());

            if ($message !== null) {
                return $redirect->withErrors(['code' => $message]);
            }

            return $notice === null ? $redirect : $redirect->with('notice', ['for' => 'login_code', 'text' => $notice, 'undo' => null, 'tone' => 'ok']);
        }

        $redirect = redirect()->route($guard->loginRoute());

        if ($message !== null) {
            $redirect = $redirect->withErrors(['email' => $message]);
        }

        return $email === null ? $redirect : $redirect->withInput(['email' => $email]);
    }

    private static function guard(LoginGuard $guard): SessionGuard
    {
        $auth = Auth::guard($guard->value);

        if (! $auth instanceof SessionGuard) {
            throw new LogicException('ログインの guard の形が違います。');
        }

        return $auth;
    }
}
