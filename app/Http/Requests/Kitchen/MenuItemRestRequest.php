<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 品目の「出す／休み」の切り替え（設計書 Q-43・<x-toggle-form>）。
 * serve は切り替えた後の形（1＝出す・0＝休み）。押し直しても同じ形になる（冪等）。
 * 「取り消す」は URL の serve で前の形を送る。
 */
final class MenuItemRestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'serve' => ['required', 'in:0,1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'serve.required' => '出すか休みかを選んでください',
            'serve.in' => '出すか休みかを選んでください',
        ];
    }

    /**
     * 休みにするか。
     */
    public function resting(): bool
    {
        return ! $this->boolean('serve');
    }
}
