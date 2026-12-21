<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 現場に店を紐づけて QR を出すときの入力（設計書 §6-1 O-2・O-3・admin-design QR-1・QR-2）。店の側から紐づけるときは KitchenAssignRequest。
 * 受けるのは選んだ店の id だけ。公開の店か・出せるかは SiteQrIssuer が tx の中で引き直して確かめる。
 */
final class SiteAssignRequest extends FormRequest
{
    /** 運営者の組の route だけで使う（ログインは auth:operator が見る） */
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
            // numeric を先に置く。true は integer を通ってしまうが、numeric で断れる
            'kitchen_id' => ['required', 'numeric', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'kitchen_id.required' => '店を選んでください',
            'kitchen_id.numeric' => '店を選んでください',
            'kitchen_id.integer' => '店を選んでください',
            'kitchen_id.min' => '店を選んでください',
        ];
    }

    /** 選んだ店の id */
    public function kitchenId(): int
    {
        return $this->integer('kitchen_id');
    }
}
