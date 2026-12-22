<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Auth\LoginGuard;
use App\Http\Controllers\Auth\LoginFlow;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\ForgotPasswordRequest;
use App\Http\Requests\Ops\LinkCheckRequest;
use App\Http\Requests\Ops\SetPasswordRequest;
use App\Services\Auth\LoginCodes;
use App\Services\Auth\TrustedDevices;
use App\Services\Ops\OperatorPasswordSetup;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

/**
 * 運営者のパスワードの再設定（設計書 §11-5 の 4・§11-4 の 7）。broker は operators（60 分）。
 * 返事はいつも同じ（メールがあるか・パスワードを決めた人かを出さない）。
 * 招待しただけ（password_set_at が null）の人には送らない（招待のリンクで決める）。
 * リンクを開いただけ（GET）では token を使わない。ボタン（POST）で確かめ、同じ画面でパスワードを決める。
 * 決めたら、信じた端末を全部消し（Service の tx の中）、確認コードの数えとこのブラウザの待ちも消し、リンクを開いた端末だけを信じ直す（D-102）。
 */
final class PasswordResetController extends Controller
{
    /** 送った後の画面に替える flash のキー */
    private const string SENT = 'ops_forgot_sent';

    public function create(Request $request): View
    {
        return view($request->session()->get(self::SENT) === true ? 'ops.forgot-sent' : 'ops.forgot');
    }

    public function store(ForgotPasswordRequest $request): RedirectResponse
    {
        // 結果（送った・いない・間もない）は見ない。メールは Operator::sendPasswordResetNotification がキューに積む
        Password::broker(OperatorPasswordSetup::RESET_BROKER)
            ->sendResetLink(OperatorPasswordSetup::resetCredentials($request->email()));

        return redirect()->route('public.ops.forgot')->with(self::SENT, true);
    }

    public function edit(Request $request): View
    {
        return view('ops.reset', LinkPage::pageState($request));
    }

    public function check(LinkCheckRequest $request, OperatorPasswordSetup $setup): View
    {
        return view('ops.reset', LinkPage::checked($request, $setup->resetLinkValid($request->email(), $request->token())));
    }

    public function update(SetPasswordRequest $request, OperatorPasswordSetup $setup, LoginCodes $codes, LoginFlow $flow): RedirectResponse
    {
        $operator = $setup->reset($request->email(), $request->token(), $request->password());

        if ($operator === null) {
            return redirect()->route('public.ops.reset', ['token' => $request->token(), 'email' => $request->email()])
                ->withErrors(['token' => LinkPage::INVALID]);
        }

        // 盗まれて上限まで使われた持ち主も、決め直した後は入れるように（tx の外で消す）
        $codes->clearCounters($operator);
        // このブラウザの古い待ちを消す（残すと、ログインの画面がコードの画面へ送り、知らせが出ない）
        $codes->cancel($request->session(), LoginGuard::Operator);

        return $flow->trustDevice(
            redirect()->route('public.ops.login')->with('notice', LinkPage::doneNotice()),
            $operator,
            TrustedDevices::VIA_RESET,
        );
    }
}
