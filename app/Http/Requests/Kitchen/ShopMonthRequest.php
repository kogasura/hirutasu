<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Http\Requests\Kitchen\Concerns\ChecksCalendarMonth;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * お店の画面（GET）の入力。営業日のカレンダーの月（設計書 §6-2 K-9・§13-2・D-63）。店の id は受けない（店はログインの店の文脈で決まる）。
 * month（'Y-m'・省けば今月）。断ったら今月のお店の画面へ戻す。
 */
final class ShopMonthRequest extends FormRequest
{
    use ChecksCalendarMonth;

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
        throw new HttpResponseException(redirect()->route('kitchen.shop'));
    }
}
