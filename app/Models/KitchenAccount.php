<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\PiiEncrypted;
use App\Domain\Text\JpText;
use App\Mail\Kitchen\PasswordResetMail;
use App\Models\Concerns\GuardsStateColumns;
use App\Models\Concerns\StoresDatesInUtc;
use App\Models\Contracts\HasStateColumns;
use App\Support\Crypto\PiiCrypto;
use Carbon\CarbonImmutable;
use Database\Factories\KitchenAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Mail;
use LogicException;

/**
 * 店のオーナーのログイン（設計書 §10-3・§11-4）。guard は kitchen。1 ログインに店は 1 つ。
 * 氏名と電話は暗号文の列（owner_name_enc・owner_phone_enc）に置き、モデルの上では owner_name・owner_phone で読み書きする。
 * 暗号文の列に暗号文でない値を書くと、保存の前に LogicException で断る（平文を置かない）。
 * 生成列（active_kitchen_key・active_email_key）は DB が決める。読むだけで書かない。
 * 生成列は refresh() の後だけ正しい。判定に使わない。
 * 一括で埋められる列は無い（kitchen_id・disabled_at・deleted_at も）。書くのは Service から forceFill で行う。
 * 状態の列（stateColumns）は StateWrites::run の中でしか書き換えられない（§11-2 の 7）。
 * login_version はログインの版（O-7）。ログインを止めたとき・パスワードを決め直したときに上げ、前からのセッションを切る（App\Auth\KitchenLoginVersion）。
 *
 * @property int $id
 * @property int $kitchen_id
 * @property string $email
 * @property string $password
 * @property string|null $owner_name
 * @property string|null $owner_phone
 * @property string|null $owner_name_enc
 * @property string|null $owner_phone_enc
 * @property string|null $remember_token
 * @property int $login_version
 * @property string $consent_version
 * @property CarbonImmutable $consent_at
 * @property CarbonImmutable|null $disabled_at
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable|null $last_login_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read int|null $active_kitchen_key
 * @property-read string|null $active_email_key
 * @property-read Kitchen|null $kitchen
 */
#[UseEloquentBuilder(StateGuardedBuilder::class)]
#[Hidden(['password', 'remember_token', 'owner_name_enc', 'owner_phone_enc'])]
class KitchenAccount extends Authenticatable implements HasStateColumns
{
    use GuardsStateColumns;

    /** @use HasFactory<KitchenAccountFactory> */
    use HasFactory, SoftDeletes, StoresDatesInUtc;

    /** DB が決める列。保存の前に外す */
    private const array GENERATED_COLUMNS = ['active_kitchen_key', 'active_email_key'];

    /** PII の暗号文の列。null か暗号文だけを置く */
    private const array ENCRYPTED_COLUMNS = ['owner_name_enc', 'owner_phone_enc'];

    /** DATETIME(6) に書く形（マイクロ秒まで残す） */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** 列の既定と同じ値（作ったばかりの行も、読み直さずに版を持つ） */
    protected $attributes = ['login_version' => 0];

    /**
     * 消していないオーナーに、このメールがあるか（同じメールで 2 つのロールを作らない・設計書 §4-2）。
     * 大小は列の照合順序（utf8mb4_unicode_ci）で区別しない。前後の空白は JpText::trim で落とす。
     */
    public static function emailTaken(string $email): bool
    {
        return static::query()->where('email', JpText::trim($email))->exists();
    }

    /**
     * 再設定のリンクのメールをキューに積む（broker の sendResetLink が呼ぶ・設計書 §11-4 の 7）。
     * Laravel の既定の通知は使わない。リンクは /kitchen/reset?token=…&email=…（broker は token をメールで引く）。
     * token とリンクはログに出さない。
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        Mail::to($this->email)->queue(new PasswordResetMail(route('public.kitchen.reset', ['token' => $token, 'email' => $this->email])));
    }

    public function stateColumns(): array
    {
        return ['kitchen_id', 'disabled_at', 'deleted_at'];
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

            // 値は出さない（平文の PII が記録に残るため）
            foreach (self::ENCRYPTED_COLUMNS as $column) {
                $value = $account->getAttributes()[$column] ?? null;

                if ($account->isDirty($column) && $value !== null && ! PiiCrypto::appearsEncrypted($value)) {
                    throw new LogicException("{$column} に暗号文でない値は置けません。");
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
            'owner_name' => PiiEncrypted::class.':owner_name_enc',
            'owner_phone' => PiiEncrypted::class.':owner_phone_enc',
            'login_version' => 'integer',
            'consent_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
