<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\LinkCheckRequest;
use App\Http\Requests\Ops\SetPasswordRequest;
use App\Services\Ops\OperatorPasswordSetup;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use LogicException;

/**
 * 招待を受けて、運営者がパスワードを決める（設計書 §11-5 の 3・§11-4 の 5）。broker は operator_invites（72 時間）。
 * リンクを開いただけ（GET）では token を使わない。ボタン（POST）で確かめ、同じ画面でパスワードを決める。
 * 決めたらログインさせずに、ログインの画面へ戻す。
 */
final class WelcomeController extends Controller
{
    private const string BROKER = 'operator_invites';

    public function edit(Request $request): View
    {
        return view('ops.welcome', LinkCheckRequest::pageState($request));
    }

    public function check(LinkCheckRequest $request): View
    {
        $broker = self::broker();
        // 止めた人は provider が引かない
        $operator = $broker->getUser(['email' => $request->email()]);
        $valid = $operator !== null && $broker->tokenExists($operator, $request->token());

        return view('ops.welcome', [
            'token' => $request->token(),
            'email' => $request->email(),
            'state' => $valid ? LinkCheckRequest::STATE_FORM : LinkCheckRequest::STATE_INVALID,
        ]);
    }

    public function update(SetPasswordRequest $request, OperatorPasswordSetup $setup): RedirectResponse
    {
        if (! $setup->complete($request->email(), $request->token(), $request->password())) {
            return redirect()->route('public.ops.welcome', ['token' => $request->token(), 'email' => $request->email()])
                ->withErrors(['token' => LinkCheckRequest::INVALID]);
        }

        return redirect()->route('public.ops.login')->with('notice', LinkCheckRequest::doneNotice());
    }

    private static function broker(): PasswordBroker
    {
        $broker = Password::broker(self::BROKER);

        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('招待の broker の形が違います。');
        }

        return $broker;
    }
}
