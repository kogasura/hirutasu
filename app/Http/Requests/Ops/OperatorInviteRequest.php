<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Text\JpText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 運営者を招待するときの入力（設計書 §11-5 の 2）。
 * メールは ASCII の 254 字まで（operators.email の長さ）。形は email:filter で見る（OperatorInvitation と同じ filter_var）。
 * 表示名は 1 行の名前なので、制御文字・改行・向きを変える字を断る（ZWJ は通す）。長さは operators.display_name に合わせる。
 */
final class OperatorInviteRequest extends FormRequest
{
    use NormalizesEmail {
        prepareForValidation as normalizeEmail;
    }

    /** 1 行の名前で断る字（制御文字・行と段の区切り・向きを変える字） */
    private const string FORBIDDEN_IN_NAME = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** 運営者の組の route だけで使う（ログインは auth:operator が見る） */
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
            'email' => ['required', 'string', 'max:254', 'regex:/\A[\x21-\x7E]+\z/', 'email:filter'],
            'display_name' => ['required', 'string', 'max:50', 'not_regex:'.self::FORBIDDEN_IN_NAME],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'メールを入れてください',
            'email.string' => 'メールの形が違います',
            'email.max' => 'メールの形が違います',
            'email.regex' => 'メールの形が違います',
            'email.email' => 'メールの形が違います',
            'display_name.required' => '表示名を入れてください',
            'display_name.string' => '表示名を入れてください',
            'display_name.max' => '表示名は 50 字までにしてください',
            'display_name.not_regex' => '表示名に使えない字が入っています',
        ];
    }

    /**
     * 検証の前に、メールを小文字にそろえ、メールと表示名の前後の空白を落とす。
     */
    protected function prepareForValidation(): void
    {
        $this->normalizeEmail();

        $name = $this->input('display_name');

        if (is_string($name)) {
            $this->merge(['display_name' => JpText::trim($name)]);
        }
    }

    /** 検証を通った表示名 */
    public function displayName(): string
    {
        return $this->string('display_name')->toString();
    }
}
