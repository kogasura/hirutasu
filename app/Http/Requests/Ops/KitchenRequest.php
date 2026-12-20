<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Kitchen\KitchenStatus;
use App\Domain\Text\JpText;
use App\Http\Requests\Kitchen\Concerns\ChecksShopProfile;
use App\Models\Kitchen;
use Illuminate\Foundation\Http\FormRequest;
use LogicException;

/**
 * 運営者が店の情報を直す入力（admin-design K-20〜K-23・設計書 O-23・D-85）。
 * 7 項目の決まりは弁当屋の「お店の情報」と同じ物（ChecksShopProfile）。電話を必須にするかは、route の店（直す対象）の状態で決める。
 * 写真の上限（image_quota）は運営者だけの項目。0〜500 の整数（Q-25）。今の写真の数より小さくできないことは、
 * 店の行を握ったまま数える KitchenAdmin::update が見る。店の id は入力から受けない（route のモデルの解決で引いた店）。
 */
final class KitchenRequest extends FormRequest
{
    use ChecksShopProfile;

    /** 写真の上限の上限 */
    public const int IMAGE_QUOTA_MAX = 500;

    /** 運営者の組の route だけで使う（ログインは auth:operator が見る） */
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
            ...$this->shopProfileRules(),
            // numeric を先に置く。true は integer と between を通ってしまうが、numeric で断れる
            'image_quota' => ['required', 'bail', 'numeric', 'integer', 'between:0,'.self::IMAGE_QUOTA_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $quota = '写真の上限は 0〜'.self::IMAGE_QUOTA_MAX.' の整数で入れてください';

        return [
            ...self::shopProfileMessages(),
            'image_quota.required' => '写真の上限を入れてください',
            'image_quota.numeric' => $quota,
            'image_quota.integer' => $quota,
            'image_quota.between' => $quota,
        ];
    }

    /** 確かめた後の写真の上限 */
    public function imageQuota(): int
    {
        return $this->integer('image_quota');
    }

    /** route の店（消した店は route のモデルの解決で 404 になる） */
    public function kitchen(): Kitchen
    {
        $kitchen = $this->route('kitchen');

        if (! $kitchen instanceof Kitchen) {
            throw new LogicException('店の情報を直す口は {kitchen} の route でだけ使う。');
        }

        return $kitchen;
    }

    /**
     * 誤りのときは、店の情報を直す画面へ戻す。
     */
    protected function getRedirectUrl(): string
    {
        return route('ops.kitchens.edit', $this->kitchen());
    }

    /**
     * 7 項目の空白を落とす。写真の上限は、前後の空白を落とし、日本語のキーボードで打った全角の数字を半角にする。
     * 正しくない UTF-8 は触らずに残し、numeric で断る。
     */
    protected function prepareForValidation(): void
    {
        $this->prepareShopProfile();

        $quota = $this->input('image_quota');

        if (is_string($quota) && mb_check_encoding($quota, 'UTF-8')) {
            $quota = mb_convert_kana(JpText::trim($quota), 'n', 'UTF-8');
            $this->merge(['image_quota' => $quota === '' ? null : $quota]);
        }
    }

    /**
     * 直す店が、お店を始めた後か（DRAFT でない）。
     */
    private function shopStarted(): bool
    {
        return $this->kitchen()->status !== KitchenStatus::Draft;
    }
}
