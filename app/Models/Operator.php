<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Text\JpText;
use Carbon\CarbonImmutable;
use Database\Factories\OperatorFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * 運営者（設計書 §10-3・§11-5）。guard は operator。
 * 招待の行は使えないパスワードで作り、パスワードを決めたときに password_set_at を立てる。
 * 一括で埋められる列は無い。書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property string $email
 * @property string $password
 * @property CarbonImmutable|null $password_set_at
 * @property CarbonImmutable|null $disabled_at
 * @property CarbonImmutable|null $last_login_at
 * @property string|null $remember_token
 * @property string $display_name
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Hidden(['password', 'remember_token'])]
class Operator extends Authenticatable
{
    /** @use HasFactory<OperatorFactory> */
    use HasFactory;

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** disabled_at を一括で埋めさせない（設計書 §10-3） */
    protected $fillable = [];

    /**
     * 運営者に、このメールがあるか（同じメールで 2 つのロールを作らない・設計書 §4-2）。
     * 運営者の行は消さないので、止めた運営者も数える。
     * 大文字と小文字を区別しない。前後の空白は JpText::trim で落とす。
     */
    public static function emailTaken(string $email): bool
    {
        return static::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(JpText::trim($email))])
            ->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'password_set_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
