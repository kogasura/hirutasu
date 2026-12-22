<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

/**
 * オーナーが「ログインしたまま」の cookie で入り直したら、同じ中身の cookie を新しい期限で出し直す（D-93）。
 * Laravel は cookie をパスワードでのログインのときにしか出さないので、このままだとログインから 1 年で切れる。
 * 出し直すと、使っている間は期限が延びていく（入り直すのはセッションが切れた後の最初の要求）。
 * remember_token は作り直さない（ほかの端末の「ログインしたまま」を切らないため）。運営者（guard operator）には効かせない。
 * Laravel が app/Listeners から見つけて登録する。
 */
final class RefreshKitchenRememberCookie
{
    private const string GUARD = 'kitchen';

    public function __construct(private readonly AuthFactory $auth) {}

    public function handle(Login $event): void
    {
        if ($event->guard !== self::GUARD || ! $event->remember) {
            return;
        }

        $guard = $this->auth->guard(self::GUARD);

        // viaRemember は要求の間ずっと真のまま残るので、これだけでは「この Login が cookie での入り直しか」は分からない
        if (! $guard instanceof SessionGuard || ! $guard->viaRemember()) {
            return;
        }

        $name = $guard->getRecallerName();
        $cookies = $guard->getCookieJar();

        // パスワードでのログイン（attempt・login）は本体がもう cookie を積んでいる。上書きしない
        if ($cookies->hasQueued($name)) {
            return;
        }

        $value = $guard->getRequest()->cookies->get($name);

        if (! is_string($value) || $value === '') {
            return;
        }

        // 受けた cookie が、この知らせの利用者の物のときだけ出し直す（別のアカウントの cookie で上書きしない）
        $recaller = new Recaller($value);
        $id = $event->user->getAuthIdentifier();
        $token = $event->user->getRememberToken();

        if (! $recaller->valid()
            || ! (is_int($id) || is_string($id))
            || $recaller->id() !== (string) $id
            || ! is_string($token)
            || ! hash_equals($token, $recaller->token())) {
            return;
        }

        $cookies->queue($cookies->make($name, $value, config()->integer('auth.guards.'.self::GUARD.'.remember')));
    }
}
