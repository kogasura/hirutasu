<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kitchen;

use App\Auth\LoginGuard;
use App\Http\Controllers\Auth\LoginCodeController as BaseLoginCodeController;
use Illuminate\View\View;

/**
 * 店のオーナーの、新しい端末の確認コード（D-102・設計書 §11-4 の 12・§13-2）。中身は App\Http\Controllers\Auth\LoginCodeController。
 * 合えば「ログインしたまま」で入る（D-95）。
 */
final class LoginCodeController extends BaseLoginCodeController
{
    protected function guard(): LoginGuard
    {
        return LoginGuard::Kitchen;
    }

    protected function page(): View
    {
        return view('kitchen.login-code');
    }
}
