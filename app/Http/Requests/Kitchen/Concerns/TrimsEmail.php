<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen\Concerns;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 入力のメールの前後の空白を、検証の前に落とす（JpText::trim）。
 *
 * @phpstan-require-extends FormRequest
 */
trait TrimsEmail
{
    public function email(): string
    {
        return $this->string('email')->toString();
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => JpText::trim($email)]);
        }
    }
}
