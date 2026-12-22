<?php

declare(strict_types=1);

namespace App\Http\Controllers\Ops;

use App\Auth\LoginGuard;
use App\Http\Controllers\Auth\LoginCodeController as BaseLoginCodeController;
use Illuminate\View\View;

/**
 * 運営者の、新しい端末の確認コード（D-102・設計書 §11-5 の 8・§13-2）。中身は App\Http\Controllers\Auth\LoginCodeController。
 * 合っても「ログインしたまま」は使わない。
 */
final class LoginCodeController extends BaseLoginCodeController
{
    protected function guard(): LoginGuard
    {
        return LoginGuard::Operator;
    }

    protected function page(): View
    {
        return view('ops.login-code');
    }
}
