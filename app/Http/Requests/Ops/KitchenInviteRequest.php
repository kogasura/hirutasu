<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * お店を招待するときの入力。メール（必須）と店名（任意）。
 * 同じ画面の絞り込みの欄（email・name）にエラーと前の入力が出ないよう、名前を invite_ で分ける。
 * メールの決まりは OperatorInviteRequest と、店名の決まり（50 字まで・使えない字）は SetupRequest と同じ。
 * 検証の前に前後の空白を落とし、メールは小文字にそろえる。
 */
final class KitchenInviteRequest extends FormRequest
{
    /** 「招待する」の節の id（ops/kitchen-accounts/index.blade.php）。form は画面の下にあるので、断ったときはここへ戻す */
    public const string SECTION_ID = 'kitchen-invite';

    /** 店名の長さ */
    private const int NAME_MAX = 50;

    /** 1 行の名前で断る字（制御文字・行と段の区切り・向きを変える字） */
    private const string FORBIDDEN_IN_NAME = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** 運営者の組の route だけで使う（ログインは auth:operator が見る） */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'invite_email' => ['required', 'string', 'max:254', 'regex:/\A[\x21-\x7E]+\z/', 'email:filter'],
            'invite_name' => ['nullable', 'string', 'max:'.self::NAME_MAX, 'not_regex:'.self::FORBIDDEN_IN_NAME],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            // 「属性.規則」のキーが無い規則は、属性だけのキーの字になる
            'invite_email' => 'メールの形が違います',
            'invite_email.required' => 'メールを入れてください',
            'invite_name' => '店名に使えない字が入っています',
            'invite_name.max' => '店名は '.self::NAME_MAX.' 字までにしてください',
        ];
    }

    public function email(): string
    {
        return $this->string('invite_email')->toString();
    }

    /** 店名。入れなければ null */
    public function kitchenName(): ?string
    {
        return $this->filled('invite_name') ? $this->string('invite_name')->toString() : null;
    }

    protected function getRedirectUrl(): string
    {
        return parent::getRedirectUrl().'#'.self::SECTION_ID;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('invite_email');
        $name = $this->input('invite_name');

        if (is_string($email)) {
            $this->merge(['invite_email' => strtolower(JpText::trim($email))]);
        }

        if (is_string($name)) {
            $this->merge(['invite_name' => JpText::trim($name)]);
        }
    }
}
