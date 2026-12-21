<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Kitchen\KitchenStatus;
use App\Http\Requests\Kitchen\Concerns\ChecksShopProfile;
use App\Support\Kitchen\KitchenContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * お店の情報の入力（設計書 §6-2 K-3）。店の id は受けない（店はログインのアカウントで決まる）。
 * 営業する曜日は毎週の休みの画面（WeekdaysRequest）で、定休日の字の欄は D-63 で外した（どちらも受けず、書かない）。
 * 7 項目の決まり（空白の落とし方・長さ・使えない字・電話の形）は ChecksShopProfile（運営者の口と同じ・D-85）。
 * 電話は、お店を始めた後（DRAFT でない店）は必須（ユーザーの決定 2026-11-30）。店の状態は店の文脈（KitchenContext）から読む。
 */
final class ShopRequest extends FormRequest
{
    use ChecksShopProfile;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return $this->shopProfileRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::shopProfileMessages();
    }

    /**
     * 誤りのときは、お店の情報を直す画面へ戻す（お店の画面は見せるだけで、欄が無い）。
     */
    protected function getRedirectUrl(): string
    {
        return route('kitchen.shop.edit');
    }

    protected function prepareForValidation(): void
    {
        $this->prepareShopProfile();
    }

    /**
     * 文脈の店が、お店を始めた後か（DRAFT でない）。店の id は入力から受けない。
     */
    private function shopStarted(): bool
    {
        return $this->container->make(KitchenContext::class)->kitchen()->status !== KitchenStatus::Draft;
    }
}
