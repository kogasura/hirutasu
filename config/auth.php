<?php

declare(strict_types=1);

use App\Models\KitchenAccount;
use App\Models\Operator;

/*
| ログイン（設計書 §4-2・§11-4・§11-5）。
| 店のオーナーと運営者は、別の guard（kitchen・operator）と別の表で見分ける。
| セッションの鍵も guard ごとに別なので、片方でログインしても、もう片方には入れない。
*/
return [

    // 既定は店のオーナー。運営者の画面は guard を名指しする
    'defaults' => [
        'guard' => 'kitchen',
        'passwords' => 'kitchen_accounts',
    ],

    // web の guard と users の provider・broker は Laravel が既定として足すが、使わない（null で上書きして消す）
    'guards' => [
        'web' => null,

        // オーナーはいつも「ログインしたまま」（切り替えは出さない・D-95）。remember は、その cookie の期限（分）。365 日（60 × 24 × 365）。
        // cookie で入り直すたびに、同じ中身で期限を出し直す（App\Listeners\RefreshKitchenRememberCookie）
        'kitchen' => [
            'driver' => 'session',
            'provider' => 'kitchen_accounts',
            'remember' => 525600,
        ],

        // 運営者は「ログインしたまま」を使わない（ログインの画面に出さない）。
        // それでも remember の cookie ができたときに備え、期限を 120 分に縮める（本体の既定は 400 日）。
        // remember は guard ごとに決められる（AuthManager が SessionGuard::setRememberDuration に渡す）
        'operator' => [
            'driver' => 'session',
            'provider' => 'operators',
            'remember' => 120,
        ],
    ],

    // active_eloquent は、止めたログイン（disabled_at）と消したログインを引かない（App\Providers\AuthServiceProvider）
    'providers' => [
        'users' => null,

        'kitchen_accounts' => [
            'driver' => 'active_eloquent',
            'model' => KitchenAccount::class,
        ],

        'operators' => [
            'driver' => 'active_eloquent',
            'model' => Operator::class,
        ],
    ],

    /*
    | パスワードの broker。expire は分、throttle は秒。
    | 運営者の招待は、再設定と別の broker にする（期限 72 時間・設計書 §10-3）。
    */
    'passwords' => [
        'users' => null,

        'kitchen_accounts' => [
            'provider' => 'kitchen_accounts',
            'table' => 'password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],

        'operators' => [
            'provider' => 'operators',
            'table' => 'operator_password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],

        'operator_invites' => [
            'provider' => 'operators',
            'table' => 'operator_invites',
            'expire' => 4320,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
