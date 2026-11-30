<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\KitchenAccount;
use Illuminate\Contracts\Session\Session;

/**
 * オーナーのログインの版をセッションで照らす（設計書 §6-1 O-7）。
 * セッションの行は user_id を持たない（NoTrackingDatabaseSessionHandler）ので、オーナーのセッションを DB から選んで消せない。
 * 代わりに、ログインのときに kitchen_accounts.login_version をセッションへ写し、要求のたびに今の版と比べる。
 * ログインを止めたとき・パスワードを決め直したときに版を上げると、前からのセッションは次の要求で切れる。
 *
 * 写すのはログインの知らせ（Login・App\Listeners\RememberKitchenLoginVersion）。「ログインしたまま」の cookie で入り直したときも届く。
 * 版を持たないセッション（この仕組みより前のセッション・テストの actingAs・Login の知らせを通らないログイン）は版 0 とみなす。
 * 一度も止めず・決め直していないアカウント（版 0）なら通し、版を上げた後なら切る（知らせを通らない道で版の照らしをすり抜けさせない）。
 */
final class KitchenLoginVersion
{
    /** セッションの鍵 */
    public const string SESSION_KEY = 'kitchen_login_version';

    /**
     * 今の版をセッションに写す。
     */
    public static function remember(Session $session, KitchenAccount $account): void
    {
        $session->put(self::SESSION_KEY, $account->login_version);
    }

    /**
     * セッションの版が今の版と同じか。版が無ければ 0 とみなして比べる。
     */
    public static function holds(Session $session, KitchenAccount $account): bool
    {
        return $session->get(self::SESSION_KEY, 0) === $account->login_version;
    }
}
