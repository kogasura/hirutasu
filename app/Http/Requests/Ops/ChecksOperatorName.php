<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 運営者のユーザー名（operators.display_name）の検査。招待（OperatorInviteRequest）と名前の変更（OperatorRenameRequest）で共にする。
 * 必須・50 字まで。使えない字は店名（KitchenInviteRequest）と同じ。前後の空白は検証の前に落とす。
 *
 * @phpstan-require-extends FormRequest
 */
trait ChecksOperatorName
{
    /** ユーザー名の長さ（operators.display_name の長さ） */
    private const int NAME_MAX = 50;

    /** 1 行の名前で断る字（制御文字・行と段の区切り・向きを変える字） */
    private const string FORBIDDEN_IN_NAME = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** 検証を通ったユーザー名 */
    public function displayName(): string
    {
        return $this->string('display_name')->toString();
    }

    /**
     * @return array<string, list<string>>
     */
    private function displayNameRules(): array
    {
        return [
            'display_name' => ['required', 'string', 'max:'.self::NAME_MAX, 'not_regex:'.self::FORBIDDEN_IN_NAME],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function displayNameMessages(): array
    {
        return [
            // 「属性.規則」のキーが無い規則は、属性だけのキーの字になる
            'display_name' => 'ユーザー名に使えない字が入っています',
            'display_name.required' => 'ユーザー名を入れてください',
            'display_name.max' => 'ユーザー名は '.self::NAME_MAX.' 字までにしてください',
        ];
    }

    private function trimDisplayName(): void
    {
        $name = $this->input('display_name');

        if (is_string($name)) {
            $this->merge(['display_name' => JpText::trim($name)]);
        }
    }
}
