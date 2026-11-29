<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Http\Controllers\Kitchen\PasswordResetController;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * 再設定のリンクを確かめる入力（設計書 §11-4 の 7）。リンクの token とメールを、ボタンの form の hidden で受ける。
 * 形が違うときも、token が違うときと同じ断りにする（どこが違うかを出さない）。
 */
final class ResetCheckRequest extends FormRequest
{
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
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'max:254'],
        ];
    }

    public function token(): string
    {
        return $this->string('token')->toString();
    }

    public function email(): string
    {
        return $this->string('email')->toString();
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(PasswordResetController::refuse());
    }
}
