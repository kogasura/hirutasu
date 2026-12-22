<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Auth\LoginGuard;
use App\Http\Controllers\Auth\LoginFlow;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ForgotRequest;
use App\Http\Requests\Kitchen\ResetCheckRequest;
use App\Http\Requests\Kitchen\ResetRequest;
use App\Models\KitchenAccount;
use App\Services\Auth\LoginCodes;
use App\Services\Auth\TrustedDevices;
use App\Services\Kitchen\OwnerPasswordReset;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use Illuminate\View\View;
use LogicException;

/**
 * 店のオーナーのパスワードの再設定（設計書 §11-4 の 7・§13-2）。Laravel の Password broker（kitchen_accounts）を使う。
 * 1. /kitchen/forgot でメールを受け、broker がリンクのメールを積む（KitchenAccount::sendPasswordResetNotification）。
 *    返事はいつも「メールを送りました」（メールの有無を出さない）。
 * 2. リンク（/kitchen/reset?token=…&email=…）を開いただけでは token を使わない。ボタン（POST）で確かめる。
 * 3. 確かめたら token とメールを暗号にして session に置き、パスワードの画面（GET /kitchen/reset）へ。
 * 4. パスワードを決めたら token を消し、ログインの版を上げて（ほかのセッションを切る）、ログインさせずにログインの画面へ。
 *    信じた端末は全部消し、確認コードの数えとこのブラウザの待ちも消し、リンクを開いた端末だけを信じ直す（D-105・App\Services\Kitchen\OwnerPasswordReset）。
 * 止めたログインと消したログインは、provider（active_eloquent）が引かないので、メールも送らず、決めることもできない。
 */
final class PasswordResetController extends Controller
{
    /** broker の名前（config/auth.php） */
    private const string BROKER = 'kitchen_accounts';

    /** 確かめた token とメールを置く session の鍵 */
    private const string PENDING = 'kitchen_reset';

    /** リンクを確かめる最短の時間（マイクロ秒）。broker の再設定と同じ 0.2 秒 */
    private const int TIMEBOX_MICROSECONDS = 200000;

    /** リンクを使えないときの文（期限切れ・でたらめ・使ったあと・止めたログインで同じ） */
    private const string REFUSED = 'このリンクは使えません。もう一度メールを送ってください';

    public function forgot(): View
    {
        return session('kitchen_forgot_sent') === true
            ? view('kitchen.forgot-sent')
            : view('kitchen.forgot');
    }

    public function sendLink(ForgotRequest $request): RedirectResponse
    {
        // 返す値（送った・いない・間もない）は見ない。どれでも同じ返事にする
        self::broker()->sendResetLink(['email' => $request->email()]);

        return redirect()->route('public.kitchen.forgot')->with('kitchen_forgot_sent', true);
    }

    /**
     * リンクを開いた先。token は使わない。ボタンの form に hidden で渡すだけ。
     * リンクが無ければ、確かめた後のパスワードの画面か、断り。
     */
    public function show(Request $request): View|RedirectResponse
    {
        $token = $request->query('token');
        $email = $request->query('email');

        if (is_string($token) && $token !== '' && is_string($email) && $email !== '') {
            return view('kitchen.reset', ['step' => 'confirm', 'token' => $token, 'email' => $email]);
        }

        $pending = self::pending($request);

        if ($pending === null) {
            return self::refuse();
        }

        return view('kitchen.reset', ['step' => 'password', 'email' => $pending['email']]);
    }

    public function check(ResetCheckRequest $request): RedirectResponse
    {
        $broker = self::broker();

        // メールが無いときも、token を比べるときと同じだけ待つ（待ち時間でメールの有無を出さない）
        $account = (new Timebox)->call(static function () use ($broker, $request): ?KitchenAccount {
            $account = $broker->getUser(['email' => $request->email()]);

            return $account instanceof KitchenAccount && $broker->tokenExists($account, $request->token()) ? $account : null;
        }, self::TIMEBOX_MICROSECONDS);

        if ($account === null) {
            $request->session()->forget(self::PENDING);

            return self::refuse();
        }

        // session の表に生の token を置かない
        $request->session()->put(self::PENDING, Crypt::encrypt([
            'email' => $account->email,
            'token' => $request->token(),
        ]));

        return redirect()->route('public.kitchen.reset');
    }

    public function store(ResetRequest $request, OwnerPasswordReset $reset, LoginCodes $codes, LoginFlow $flow): RedirectResponse
    {
        $pending = self::pending($request);

        if ($pending === null) {
            return self::refuse();
        }

        $account = $reset->reset($pending['email'], $pending['token'], $request->password());

        $request->session()->forget(self::PENDING);

        if ($account === null) {
            return self::refuse();
        }

        // 盗まれて上限まで使われた持ち主も、決め直した後は入れるように（tx の外で消す）
        $codes->clearCounters($account);
        // このブラウザの古い待ちを消す（残すと、ログインの画面がコードの画面へ送り、「パスワードを決めました」が出ない）
        $codes->cancel($request->session(), LoginGuard::Kitchen);

        return $flow->trustDevice(
            redirect()->route('public.kitchen.login')->with('kitchen_login_notice', 'パスワードを決めました'),
            $account,
            TrustedDevices::VIA_RESET,
        );
    }

    /**
     * リンクを使えないときの返事。再設定のメールを頼む画面へ戻し、上に断りを出す。
     */
    public static function refuse(): RedirectResponse
    {
        return redirect()->route('public.kitchen.forgot')->with('kitchen_reset_refused', self::REFUSED);
    }

    /**
     * 確かめた token とメール。無いか読めなければ null。
     *
     * @return array{email: string, token: string}|null
     */
    private static function pending(Request $request): ?array
    {
        $value = $request->session()->get(self::PENDING);

        if (! is_string($value)) {
            return null;
        }

        try {
            $pending = Crypt::decrypt($value);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($pending) || ! is_string($pending['email'] ?? null) || ! is_string($pending['token'] ?? null)) {
            return null;
        }

        return ['email' => $pending['email'], 'token' => $pending['token']];
    }

    private static function broker(): PasswordBroker
    {
        $broker = Password::broker(self::BROKER);

        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('再設定の broker の形が違います。');
        }

        return $broker;
    }
}
