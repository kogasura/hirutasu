<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Auth\LoginFlow;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\LinkCheckRequest;
use App\Http\Requests\Ops\SetPasswordRequest;
use App\Services\Auth\TrustedDevices;
use App\Services\Ops\OperatorPasswordSetup;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 招待を受けて、運営者がパスワードを決める（設計書 §11-5 の 3・§11-4 の 5）。broker は operator_invites（72 時間）。
 * リンクを開いただけ（GET）では token を使わない。ボタン（POST）で確かめ、同じ画面でパスワードを決める。
 * 決めたらログインさせずに、ログインの画面へ戻す。リンクを開いた端末は信じる（次のログインでコードを聞かない・D-105）。
 */
final class WelcomeController extends Controller
{
    public function edit(Request $request): View
    {
        return view('ops.welcome', LinkPage::pageState($request));
    }

    public function check(LinkCheckRequest $request, OperatorPasswordSetup $setup): View
    {
        return view('ops.welcome', LinkPage::checked($request, $setup->inviteLinkValid($request->email(), $request->token())));
    }

    public function update(SetPasswordRequest $request, OperatorPasswordSetup $setup, LoginFlow $flow): RedirectResponse
    {
        $operator = $setup->complete($request->email(), $request->token(), $request->password());

        if ($operator === null) {
            return redirect()->route('public.ops.welcome', ['token' => $request->token(), 'email' => $request->email()])
                ->withErrors(['token' => LinkPage::INVALID]);
        }

        return $flow->trustDevice(
            redirect()->route('public.ops.login')->with('notice', LinkPage::doneNotice()),
            $operator,
            TrustedDevices::VIA_INVITE,
        );
    }
}
