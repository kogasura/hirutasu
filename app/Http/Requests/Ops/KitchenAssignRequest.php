<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 店を現場に紐づけて QR を出すときの入力（admin-design QR-3）。現場の側から紐づけるときは SiteAssignRequest。
 * 受けるのは選んだ現場の id だけ（数だけ）。あって稼働している現場か・出せるかは SiteQrIssuer が tx の中で引き直して確かめる。
 */
final class KitchenAssignRequest extends FormRequest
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
            'site_id' => ['required', 'numeric', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'site_id.required' => '現場を選んでください',
            'site_id.numeric' => '現場を選んでください',
            'site_id.integer' => '現場を選んでください',
            'site_id.min' => '現場を選んでください',
        ];
    }

    /** 選んだ現場の id */
    public function siteId(): int
    {
        return $this->integer('site_id');
    }
}
