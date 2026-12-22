<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Auth\LoginGuard;
use App\Domain\Auth\LoginCode;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 新しい端末の確認コードの入力（D-102）。店のオーナーと運営者で 1 つ。
 * 全角の数字・空白・ハイフンを受け、LoginCode::normalize で 6 桁の半角にそろえてから見る。
 * 形が違うときも「コードが違います」（試した数には入れない。形の違う字はどのコードとも合わない）。
 * 誤りのときは、その guard のコードの画面へ戻す。
 */
final class LoginCodeRequest extends FormRequest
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
            'code' => ['required', 'string', 'regex:'.LoginCode::PATTERN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'コードを入れてください',
            'code.*' => 'コードが違います',
        ];
    }

    /** そろえたコード */
    public function code(): string
    {
        return $this->string('code')->toString();
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        if (is_string($code)) {
            $this->merge(['code' => LoginCode::normalize($code)]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return route(LoginGuard::fromRequest($this)->codeRoute());
    }
}
