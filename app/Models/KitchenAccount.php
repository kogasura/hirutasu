<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\PiiEncrypted;
use App\Domain\Text\JpText;
use Carbon\CarbonImmutable;
use Database\Factories\KitchenAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * 店のオーナーのログイン（設計書 §10-3・§11-4）。guard は kitchen。1 ログインに店は 1 つ。
 * 氏名と電話は暗号文の列（owner_name_enc・owner_phone_enc）に置き、モデルの上では owner_name・owner_phone で読み書きする。
 * 生成列（active_kitchen_key・active_email_key）は DB が決める。読むだけで書かない。
 * 一括で埋められる列は無い。書くのは Service から forceFill で行う。
 *
 * @property int $id
 * @property int $kitchen_id
 * @property string $email
 * @property string $password
 * @property string|null $owner_name
 * @property string|null $owner_phone
 * @property string|null $remember_token
 * @property string $consent_version
 * @property CarbonImmutable $consent_at
 * @property CarbonImmutable|null $disabled_at
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable|null $last_login_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read int|null $active_kitchen_key
 * @property-read string|null $active_email_key
 * @property-read Kitchen $kitchen
 */
#[Hidden(['password', 'remember_token', 'owner_name_enc', 'owner_phone_enc'])]
class KitchenAccount extends Authenticatable
{
    /** @use HasFactory<KitchenAccountFactory> */
    use HasFactory, SoftDeletes;

    /** DB が決める列。保存の前に外す */
    private const array GENERATED_COLUMNS = ['active_kitchen_key', 'active_email_key'];

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** kitchen_id・disabled_at・deleted_at を一括で埋めさせない（設計書 §10-3） */
    protected $fillable = [];

    /**
     * 消していないオーナーに、このメールがあるか（同じメールで 2 つのロールを作らない・設計書 §4-2）。
     * 大文字と小文字を区別しない。前後の空白は JpText::trim で落とす。
     */
    public static function emailTaken(string $email): bool
    {
        return static::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(JpText::trim($email))])
            ->exists();
    }

    /**
     * @return BelongsTo<Kitchen, $this>
     */
    public function kitchen(): BelongsTo
    {
        return $this->belongsTo(Kitchen::class);
    }

    protected static function booted(): void
    {
        // 生成列に値を書くと MySQL が断る。触られていたら保存の前に外す
        static::saving(static function (self $account): void {
            foreach (self::GENERATED_COLUMNS as $column) {
                if ($account->isDirty($column)) {
                    $account->offsetUnset($column);
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            // 暗号文の列に平文を書いても、暗号にして置く
            'owner_name_enc' => PiiEncrypted::class,
            'owner_phone_enc' => PiiEncrypted::class,
            'owner_name' => PiiEncrypted::class.':owner_name_enc',
            'owner_phone' => PiiEncrypted::class.':owner_phone_enc',
            'consent_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
