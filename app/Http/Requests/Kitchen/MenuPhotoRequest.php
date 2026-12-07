<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Http\Requests\Kitchen\Concerns\ChecksMenuPhoto;
use Illuminate\Foundation\Http\FormRequest;
use LogicException;

/**
 * 品目の写真を上げる・替える入力（設計書 §6-2 K-7）。写真の検査は ChecksMenuPhoto（弁当を足す口と共にする）。
 * 品目は route の引数で受け、店の文脈で引き直す。店の id は受けない（§11-1）。
 */
final class MenuPhotoRequest extends FormRequest
{
    use ChecksMenuPhoto;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['photo' => self::photoRules('required')];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::photoMessages();
    }

    /**
     * 送られた写真の中身（作り直す前）。
     */
    public function photoBytes(): string
    {
        return $this->sentPhoto() ?? throw new LogicException('検証を通った後に呼んでください。');
    }
}
