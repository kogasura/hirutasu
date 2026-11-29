<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 入力の email の前後の空白を落とし、小文字にそろえる（運営者のメールは小文字で持つ・OperatorInvitation）。
 *
 * @phpstan-require-extends FormRequest
 */
trait NormalizesEmail
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => strtolower(JpText::trim($email))]);
        }
    }

    /** 検証を通ったメール */
    public function email(): string
    {
        return $this->string('email')->toString();
    }
}
