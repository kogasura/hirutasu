<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 運営者のパスワードの再設定のメールを頼む（設計書 §11-5 の 4）。
 */
final class ForgotPasswordRequest extends FormRequest
{
    use NormalizesEmail;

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
            'email' => ['required', 'string', 'max:254', 'email'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'メールを入れてください。',
            'email.string' => 'メールの形が違います。',
            'email.max' => 'メールの形が違います。',
            'email.email' => 'メールの形が違います。',
        ];
    }
}
