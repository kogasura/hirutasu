<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 品目を 1 つ上か下へ動かす入力（一覧の ↑↓ のボタン・ユーザーの決定 2026-12-06）。店の id は受けない（店は文脈で決まる）。
 * direction は up か down。
 * 断ったら 422（画面の form はボタンの値だけなので、欄の下に出す字が無い）。
 */
final class MenuMoveRequest extends FormRequest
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
            'direction' => ['required', 'string', 'in:up,down'],
        ];
    }

    /**
     * 上へ動かすか（false なら下へ）。
     */
    public function up(): bool
    {
        return $this->validated('direction') === 'up';
    }

    protected function failedValidation(Validator $validator): never
    {
        abort(422);
    }
}
