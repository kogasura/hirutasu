<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 1 日を営業にする・休みにする入力（設計書 §6-2 K-9・§13-2・D-63）。店の id は受けない（店はログインの店の文脈で決まる）。
 * 日は route の {date}（形と範囲は DayController が確かめ、外なら 404）。open（1＝営業する・0＝休む）。押し直しても同じ形になる。
 * 断ったら 422（画面の form は切り替えだけなので、欄の下に出す字が無い）。
 */
final class DayUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['open' => ['required', 'in:0,1']];
    }

    /** 営業にするか */
    public function open(): bool
    {
        return $this->boolean('open');
    }

    protected function failedValidation(Validator $validator): never
    {
        abort(422);
    }
}
