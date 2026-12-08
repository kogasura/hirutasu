<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\ServiceDay\CutoffRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 締切の入力（D-67・計画 docs/plan/shop-cutoff.md の C-6）。店の id は受けない（店はログインの店の文脈で決まる）。
 * cutoff_days_before は何日前か（0〜2）、cutoff_minute は JST の 0:00 からの分（360〜1200 の 30 の倍数）。範囲は CutoffRule と同じ。
 * in は字にして厳密に比べるので、01・720.0・配列は通らない。
 */
final class CutoffRequest extends FormRequest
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
        return [
            'cutoff_days_before' => ['required', Rule::in(range(CutoffRule::MIN_DAYS_BEFORE, CutoffRule::MAX_DAYS_BEFORE))],
            'cutoff_minute' => ['required', Rule::in(range(CutoffRule::MIN_MINUTE, CutoffRule::MAX_MINUTE, CutoffRule::MINUTE_STEP))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cutoff_days_before' => '締切の日を選び直してください',
            'cutoff_minute' => '締切の時刻を選び直してください',
        ];
    }

    /**
     * 確かめた後の決まり。確かめた後だけ呼ぶ。
     */
    public function rule(): CutoffRule
    {
        return new CutoffRule($this->integer('cutoff_days_before'), $this->integer('cutoff_minute'));
    }

    /**
     * 誤りのときは、締切を編集する画面へ戻す。
     */
    protected function getRedirectUrl(): string
    {
        return route('kitchen.shop.cutoff');
    }
}
