<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Auth\OperatorLoginVersion;
use App\Models\Operator;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;

/**
 * 運営者がログインしたら、ログインの版をセッションへ写す（設計書 §11-5・App\Auth\OperatorLoginVersion）。
 * Laravel が app/Listeners から見つけて登録する。
 */
final class RememberOperatorLoginVersion
{
    public function __construct(private readonly Session $session) {}

    public function handle(Login $event): void
    {
        if ($event->guard !== 'operator' || ! $event->user instanceof Operator) {
            return;
        }

        OperatorLoginVersion::remember($this->session, $event->user);
    }
}
