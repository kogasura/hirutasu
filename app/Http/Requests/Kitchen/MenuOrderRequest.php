<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * メニューの並び順の入力（一覧で動かして決める・ユーザーの決定 2026-12-06）。店の id は受けない（店は文脈で決まる）。
 * ids は品目の id を新しい順に並べた配列（ids[]）。各要素は正の整数で、重ねない。数は IDS_MAX まで。
 * 店の品目かどうかはここで見ない（MenuService::reorder が店の文脈の中で引き、引けない id は無視する）。
 * 断ったら 422（一覧は fetch で送るので、欄の下に出す字が無い・D-59。JSON の要求には JSON で返る）。
 */
final class MenuOrderRequest extends FormRequest
{
    /** 1 回に送れる id の数 */
    private const int IDS_MAX = 200;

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
            'ids' => ['required', 'array', 'list', 'max:'.self::IDS_MAX],
            // 符号・小数・空白・頭の 0 を通さない。桁は int に収まる 18 桁まで（配列は regex が断る）
            'ids.*' => ['required', 'regex:/\A[1-9][0-9]{0,17}\z/', 'distinct'],
        ];
    }

    /**
     * 検証を通った id（送られた順）。
     *
     * @return list<int>
     */
    public function ids(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->validated('ids');

        return array_map(intval(...), $ids);
    }

    protected function failedValidation(Validator $validator): never
    {
        abort(422);
    }
}
