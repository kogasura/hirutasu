<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Auth\DeviceCookie;
use App\Auth\LoginGuard;
use App\Models\KitchenAccount;
use App\Services\Auth\TrustedDevices;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Cookie\QueueingFactory;

/**
 * オーナーが「ログインしたまま」の cookie で入り直したら、同じ中身の cookie を新しい期限で出し直す（D-95）。
 * Laravel は cookie をパスワードでのログインのときにしか出さないので、このままだとログインから 1 年で切れる。
 * 出し直すと、使っている間は期限が延びていく（入り直すのはセッションが切れた後の最初の要求）。
 * remember_token は作り直さない（ほかの端末の「ログインしたまま」を切らないため）。運営者（guard operator）には効かせない。
 * 出し直したときは、この端末が信じた端末なら、その期限（行と端末の cookie）も延ばす（D-105）。毎日使う端末で、1 年たってもコードを聞かない。
 * 信じた端末でない（端末の cookie が無い・別のアカウントの物・期限切れ）なら何もしない（ここで新しく信じることはしない）。
 * Laravel が app/Listeners から見つけて登録する。
 */
final class RefreshKitchenRememberCookie
{
    private const string GUARD = 'kitchen';

    public function __construct(
        private readonly AuthFactory $auth,
        private readonly TrustedDevices $devices,
    ) {}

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

        $this->touchDevice($event, $guard, $cookies);
    }

    /**
     * 受けた端末の cookie が、この人の信じた端末なら延ばす（1 日に 1 回まで）。延ばしたら端末の cookie も出し直す。
     */
    private function touchDevice(Login $event, SessionGuard $guard, QueueingFactory $cookies): void
    {
        $token = DeviceCookie::read($guard->getRequest(), LoginGuard::Kitchen);

        if ($token === null || ! $event->user instanceof KitchenAccount) {
            return;
        }

        $device = $this->devices->find($event->user, $token);

        if ($device !== null && $this->devices->touch($device)) {
            $cookies->queue(DeviceCookie::make(LoginGuard::Kitchen, $token));
        }
    }
}
