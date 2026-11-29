<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ops\ForgotPasswordRequest;
use App\Http\Requests\Ops\LinkCheckRequest;
use App\Http\Requests\Ops\SetPasswordRequest;
use App\Models\Operator;
use App\Services\Ops\OperatorPasswordSetup;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use LogicException;

/**
 * 運営者のパスワードの再設定（設計書 §11-5 の 4・§11-4 の 7）。broker は operators（60 分）。
 * 返事はいつも同じ（メールがあるか・パスワードを決めた人かを出さない）。
 * 招待しただけ（password_set_at が null）の人には送らない（招待のリンクで決める）。
 * リンクを開いただけ（GET）では token を使わない。ボタン（POST）で確かめ、同じ画面でパスワードを決める。
 */
final class PasswordResetController extends Controller
{
    private const string BROKER = 'operators';

    /** 送った後の画面に替える flash のキー */
    private const string SENT = 'ops_forgot_sent';

    public function create(Request $request): View
    {
        return view($request->session()->get(self::SENT) === true ? 'ops.forgot-sent' : 'ops.forgot');
    }

    public function store(ForgotPasswordRequest $request): RedirectResponse
    {
        // 結果（送った・いない・間もない）は見ない。メールは Operator::sendPasswordResetNotification がキューに積む
        self::broker()->sendResetLink(self::credentials($request->email()));

        return redirect()->route('public.ops.forgot')->with(self::SENT, true);
    }

    public function edit(Request $request): View
    {
        return view('ops.reset', LinkCheckRequest::pageState($request));
    }

    public function check(LinkCheckRequest $request): View
    {
        $broker = self::broker();
        $operator = $broker->getUser(self::credentials($request->email()));
        $valid = $operator !== null && $broker->tokenExists($operator, $request->token());

        return view('ops.reset', [
            'token' => $request->token(),
            'email' => $request->email(),
            'state' => $valid ? LinkCheckRequest::STATE_FORM : LinkCheckRequest::STATE_INVALID,
        ]);
    }

    public function update(SetPasswordRequest $request, OperatorPasswordSetup $setup): RedirectResponse
    {
        if (! $setup->reset($request->email(), $request->token(), $request->password())) {
            return redirect()->route('public.ops.reset', ['token' => $request->token(), 'email' => $request->email()])
                ->withErrors(['token' => LinkCheckRequest::INVALID]);
        }

        return redirect()->route('public.ops.login')->with('notice', LinkCheckRequest::doneNotice());
    }

    /**
     * 再設定の相手を引く条件。パスワードを決めた人だけ（止めた人は provider が引かない）。
     *
     * @return array<int|string, mixed>
     */
    private static function credentials(string $email): array
    {
        return [
            'email' => $email,
            /** @param Builder<Operator> $query */
            static fn (Builder $query): Builder => $query->whereNotNull('password_set_at'),
        ];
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
