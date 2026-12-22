<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Text\JpText;
use App\Mail\Ops\PasswordResetMail;
use App\Models\Concerns\GuardsStateColumns;
use App\Models\Concerns\StoresDatesInUtc;
use App\Models\Contracts\HasStateColumns;
use Carbon\CarbonImmutable;
use Database\Factories\OperatorFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Mail;
use SensitiveParameter;

/**
 * 運営者（設計書 §10-3・§11-5）。guard は operator。
 * 招待の行は使えないパスワードで作り、パスワードを決めたときに password_set_at を立てる。
 * 一括で埋められる列は無い（disabled_at も）。書くのは Service から forceFill で行う。
 * 状態の列（stateColumns）は StateWrites::run の中でしか書き換えられない（§11-2 の 7）。
 * login_version はログインの版。止めたとき・パスワードを決め直したときに上げ、前からのセッションを切る（App\Auth\OperatorLoginVersion）。
 *
 * @property int $id
 * @property string $email
 * @property string|null $display_name ユーザー名。まだ決めていない人は null
 * @property string $password
 * @property CarbonImmutable|null $password_set_at
 * @property CarbonImmutable|null $disabled_at
 * @property CarbonImmutable|null $last_login_at
 * @property string|null $remember_token
 * @property int $login_version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseEloquentBuilder(StateGuardedBuilder::class)]
#[Hidden(['password', 'remember_token'])]
class Operator extends Authenticatable implements HasStateColumns
{
    use GuardsStateColumns;

    /** @use HasFactory<OperatorFactory> */
    use HasFactory, StoresDatesInUtc;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 列の既定と同じ値（作ったばかりの行も、読み直さずに版を持つ） */
    protected $attributes = ['login_version' => 0];

    /**
     * 運営者に、このメールがあるか（同じメールで 2 つのロールを作らない・設計書 §4-2）。
     * 運営者の行は消さないので、止めた運営者も数える。
     * 大小は列の照合順序（utf8mb4_unicode_ci）で区別しない。前後の空白は JpText::trim で落とす。
     */
    public static function emailTaken(string $email): bool
    {
        return static::query()->where('email', JpText::trim($email))->exists();
    }

    /**
     * 再設定のリンク（/ops/reset?token=…&email=…）のメールをキューに積む（設計書 §11-5 の 4）。
     * broker（operators）が token を作ってから呼ぶ。token とリンクはログに出さない。
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[SensitiveParameter] $token): void
    {
        $url = route('public.ops.reset', ['token' => $token, 'email' => $this->email]);

        Mail::to($this->email)->queue(new PasswordResetMail($url));
    }

    public function stateColumns(): array
    {
        return ['disabled_at'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'password_set_at' => 'immutable_datetime',
            'login_version' => 'integer',
            'disabled_at' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
