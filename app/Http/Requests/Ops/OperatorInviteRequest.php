<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 運営者を招待するときの入力（設計書 §11-5 の 2）。メールとユーザー名（どちらも必須）。ユーザー名の決まりは ChecksOperatorName。
 * メールは ASCII の 254 字まで（operators.email の長さ）。形は email:filter で見る（OperatorInvitation と同じ filter_var）。
 * 検証の前に、メールの前後の空白を落として小文字にそろえる（NormalizesEmail）。
 */
final class OperatorInviteRequest extends FormRequest
{
    use ChecksOperatorName;
    use NormalizesEmail {
        prepareForValidation as private normalizeEmail;
    }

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
            'email' => ['required', 'string', 'max:254', 'regex:/\A[\x21-\x7E]+\z/', 'email:filter'],
            ...$this->displayNameRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'メールを入れてください',
            'email.string' => 'メールの形が違います',
            'email.max' => 'メールの形が違います',
            'email.regex' => 'メールの形が違います',
            'email.email' => 'メールの形が違います',
            ...$this->displayNameMessages(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeEmail();
        $this->trimDisplayName();
    }
}
