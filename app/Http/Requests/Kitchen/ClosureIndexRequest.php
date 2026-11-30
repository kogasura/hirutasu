<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Http\Requests\Kitchen\Concerns\ChecksClosureMonth;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * 休業日の月表（GET）の入力（設計書 §6-2 K-9・§13-2）。店の id は受けない（店はログインの店の文脈で決まる）。
 * month（'Y-m'・省けば今月）。断ったら今月の月表へ戻す。
 */
final class ClosureIndexRequest extends FormRequest
{
    use ChecksClosureMonth;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['month' => $this->monthRules('nullable')];
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(redirect()->route('kitchen.closures'));
    }
}
