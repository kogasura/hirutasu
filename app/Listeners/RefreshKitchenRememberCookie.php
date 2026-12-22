<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Auth\Events\Login;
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

        // パスワードでのログイン（attempt・login）は本体が cookie を出す。cookie で入り直したときだけ出し直す
        if (! $guard instanceof SessionGuard || ! $guard->viaRemember()) {
            return;
        }

        $name = $guard->getRecallerName();
        $value = $guard->getRequest()->cookies->get($name);

        if (! is_string($value) || $value === '') {
            return;
        }

        $cookies = $guard->getCookieJar();
        $cookies->queue($cookies->make($name, $value, config()->integer('auth.guards.kitchen.remember')));
    }
}
