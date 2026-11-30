<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Auth\KitchenLoginVersion;
use App\Models\KitchenAccount;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;

/**
 * オーナーがログインしたら、ログインの版をセッションへ写す（設計書 §6-1 O-7・App\Auth\KitchenLoginVersion）。
 * パスワードでのログイン・登録の後のログイン・「ログインしたまま」の cookie での入り直しの、どれでも届く。
 * Laravel が app/Listeners から見つけて登録する。
 */
final class RememberKitchenLoginVersion
{
    public function __construct(private readonly Session $session) {}

    public function handle(Login $event): void
    {
        if ($event->guard !== 'kitchen' || ! $event->user instanceof KitchenAccount) {
            return;
        }

        KitchenLoginVersion::remember($this->session, $event->user);
    }
}
