<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 運営者のユーザー名を変えるときの入力。決まりは招待のときと同じ（ChecksOperatorName）。
 */
final class OperatorRenameRequest extends FormRequest
{
    use ChecksOperatorName;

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
        return $this->displayNameRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->displayNameMessages();
    }

    protected function prepareForValidation(): void
    {
        $this->trimDisplayName();
    }
}
