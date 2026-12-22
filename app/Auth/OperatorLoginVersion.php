<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\Operator;
use Illuminate\Contracts\Session\Session;

/**
 * 運営者のログインの版をセッションで照らす（設計書 §11-5）。オーナーの KitchenLoginVersion と同じ形。
 * ログインのときに operators.login_version をセッションへ写し（App\Listeners\RememberOperatorLoginVersion）、
 * 要求のたびに今の版と比べる（App\Http\Middleware\EnsureOperatorLoginVersion）。
 * 止めたとき・パスワードを決め直したときに版を上げると、前からのセッションは次の要求で切れる。止めて戻した後も使えない。
 *
 * 版を持たないセッションは版 0 とみなす（オーナーと同じ決め方）。
 * デプロイの前からのセッションと、migration が当たってからコードが切り替わるまでに前の版のコードで入ったセッションは、版を持たない。
 * 列の既定も 0 なので、デプロイだけでは誰も切れない。版を上げた後は、版を持たないセッションも切れる（すり抜けさせない）。
 */
final class OperatorLoginVersion
{
    /** セッションの鍵。同じブラウザでオーナーとしても入れるので、オーナーの鍵と分ける */
    public const string SESSION_KEY = 'operator_login_version';

    /**
     * 今の版をセッションに写す。
     */
    public static function remember(Session $session, Operator $operator): void
    {
        $session->put(self::SESSION_KEY, $operator->login_version);
    }

    /**
     * セッションの版が今の版と同じか。版が無ければ 0 とみなして比べる。
     */
    public static function holds(Session $session, Operator $operator): bool
    {
        return $session->get(self::SESSION_KEY, 0) === $operator->login_version;
    }
}
