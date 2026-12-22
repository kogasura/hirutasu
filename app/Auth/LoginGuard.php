<?php

declare(strict_types=1);

namespace App\Auth;

use App\Domain\Audit\ActorType;
use App\Models\KitchenAccount;
use App\Models\Operator;
use Illuminate\Http\Request;

/**
 * パスワードで入る 2 つの guard（店のオーナー kitchen・運営者 operator）の違いを 1 か所にまとめる（D-102）。
 * 新しい端末の確認コード・信じた端末・端末の cookie は、この違いだけを見て、同じ流れで動く。
 */
enum LoginGuard: string
{
    case Kitchen = 'kitchen';
    case Operator = 'operator';

    public static function of(KitchenAccount|Operator $account): self
    {
        return $account instanceof KitchenAccount ? self::Kitchen : self::Operator;
    }

    /**
     * 要求の route の名前から決める。運営者の入口（public.ops.*）なら operator、ほかは kitchen。
     */
    public static function fromRequest(Request $request): self
    {
        return $request->routeIs('public.ops.*') ? self::Operator : self::Kitchen;
    }

    /** trusted_devices の持ち主の列 */
    public function deviceColumn(): string
    {
        return match ($this) {
            self::Kitchen => 'kitchen_account_id',
            self::Operator => 'operator_id',
        };
    }

    /**
     * 端末の cookie の名前（頭の __Host- は DeviceCookie が付ける）。
     *
     * @return non-empty-string
     */
    public function deviceCookie(): string
    {
        return match ($this) {
            self::Kitchen => 'hirutasu_kitchen_device',
            self::Operator => 'hirutasu_ops_device',
        };
    }

    /** 「ログインしたまま」を使うか（店はいつも使う・D-95。運営者は使わない） */
    public function remember(): bool
    {
        return $this === self::Kitchen;
    }

    public function actorType(): ActorType
    {
        return match ($this) {
            self::Kitchen => ActorType::KitchenOwner,
            self::Operator => ActorType::Operator,
        };
    }

    /** 監査の target_type（action の頭にも使う） */
    public function auditTarget(): string
    {
        return match ($this) {
            self::Kitchen => 'kitchen_account',
            self::Operator => 'operator',
        };
    }

    /** アラートに出す呼び名（id の前に付ける） */
    public function label(): string
    {
        return match ($this) {
            self::Kitchen => '店のアカウント',
            self::Operator => '運営者',
        };
    }

    public function loginRoute(): string
    {
        return match ($this) {
            self::Kitchen => 'public.kitchen.login',
            self::Operator => 'public.ops.login',
        };
    }

    /** 確認コードの画面の route */
    public function codeRoute(): string
    {
        return match ($this) {
            self::Kitchen => 'public.kitchen.login.code',
            self::Operator => 'public.ops.login.code',
        };
    }

    /** パスワードを忘れたときの画面の route（確認コードのメールに載せる） */
    public function forgotRoute(): string
    {
        return match ($this) {
            self::Kitchen => 'public.kitchen.forgot',
            self::Operator => 'public.ops.forgot',
        };
    }

    /** 入った後に開く画面の route */
    public function homeRoute(): string
    {
        return match ($this) {
            self::Kitchen => 'kitchen.home',
            self::Operator => 'ops.sites.index',
        };
    }
}
