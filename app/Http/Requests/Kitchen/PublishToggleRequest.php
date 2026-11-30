<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 公開を出す・外す入力（設計書 §6-2 K-16・<x-toggle-form>）。店の id は受けない（店はログインの店の文脈で決まる）。
 * published は切り替えた後の形（1＝出す・0＝休み）で、任意。送られたら値で決める
 * （JS が動かないときの「保存する」をチェックを変えずに押しても、形はひっくり返らない）。
 * 「取り消す」の form は値を送らないので、無ければ口の向きで決める。
 * 断ったら 422（画面の form は切り替えと hidden の値だけなので、欄の下に出す字が無い）。
 */
final class PublishToggleRequest extends FormRequest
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
            'published' => ['sometimes', 'in:0,1'],
        ];
    }

    /**
     * 出すか。値が無ければ口の向き（$route）に従う。
     */
    public function publishes(bool $route): bool
    {
        return $this->has('published') ? $this->boolean('published') : $route;
    }

    protected function failedValidation(Validator $validator): never
    {
        abort(422);
    }
}
