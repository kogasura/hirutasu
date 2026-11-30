<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\Domain\Text\JpText;
use App\Domain\Time\JstDate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 店の取り決め・営業許可・保険の記録の入力（設計書 §6-1 O-21・D-39・§10-3 の kitchens）。
 * 入力はいつも任意（必須を見るのは QR の発行の関門だけ）。長さは kitchens の列に合わせる。
 * 日付は 'Y-m-d'（JST の日付）。結んだ日と保険を確かめた日は今日（JST）より後にできない。
 * 許可の期限は、結んだ日があればそれより後にする。
 */
final class KitchenComplianceRequest extends FormRequest
{
    /** 1 行の欄で断る字（制御文字・行と段の区切り・向きを変える字） */
    private const string FORBIDDEN_IN_LINE = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** 欄の名前（正しくない UTF-8 を「<欄>に使えない字が入っています」で断る） */
    private const array LABELS = [
        'agreement_version' => '取り決めの版',
        'agreement_signed_at' => '取り決めを結んだ日',
        'permit_no' => '営業許可の番号',
        'permit_expires_on' => '営業許可の期限',
        'insurance_confirmed_at' => '保険を確かめた日',
    ];

    /** 日付の下限と、許可の期限の上限（打ち間違いを断る・直す画面の min と max も読む） */
    public const string EARLIEST = '2000-01-01';

    public const string LATEST = '2099-12-31';

    /** 字の数の上限（kitchens の列に合わせる・直す画面の maxlength も読む） */
    public const int VERSION_MAX = 20;

    public const int PERMIT_NO_MAX = 50;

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
        $today = JstDate::dateOf(CarbonImmutable::now('UTC'));
        $date = ['nullable', 'bail', 'string', 'encoding:UTF-8', 'date_format:Y-m-d', 'after_or_equal:'.self::EARLIEST];

        return [
            'agreement_version' => ['nullable', 'bail', 'string', 'encoding:UTF-8', 'max:'.self::VERSION_MAX, 'not_regex:'.self::FORBIDDEN_IN_LINE],
            'agreement_signed_at' => [...$date, 'before_or_equal:'.$today],
            'permit_no' => ['nullable', 'bail', 'string', 'encoding:UTF-8', 'max:'.self::PERMIT_NO_MAX, 'not_regex:'.self::FORBIDDEN_IN_LINE],
            'permit_expires_on' => [...$date, 'before_or_equal:'.self::LATEST, $this->afterSignedAt()],
            'insurance_confirmed_at' => [...$date, 'before_or_equal:'.$today],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [];
        foreach (self::LABELS as $field => $label) {
            $messages[$field.'.string'] = $label.'を入れ直してください';
            $messages[$field.'.encoding'] = $label.'に使えない字が入っています';
        }

        foreach (['agreement_signed_at', 'permit_expires_on', 'insurance_confirmed_at'] as $field) {
            $messages[$field.'.date_format'] = self::LABELS[$field].'を日付で入れてください';
            $messages[$field.'.after_or_equal'] = self::LABELS[$field].'は '.self::EARLIEST.' より前にできません';
        }

        foreach (['agreement_version', 'permit_no'] as $field) {
            $messages[$field.'.not_regex'] = self::LABELS[$field].'に使えない字が入っています';
        }

        return [
            ...$messages,
            'agreement_version.max' => '取り決めの版は '.self::VERSION_MAX.' 字までにしてください',
            'agreement_signed_at.before_or_equal' => '取り決めを結んだ日は今日より後にできません',
            'permit_no.max' => '営業許可の番号は '.self::PERMIT_NO_MAX.' 字までにしてください',
            'permit_expires_on.before_or_equal' => '営業許可の期限は '.self::LATEST.' より後にできません',
            'insurance_confirmed_at.before_or_equal' => '保険を確かめた日は今日より後にできません',
        ];
    }

    /**
     * 検証の前に、字の前後の空白を落とす。何も残らなければ空（null）にする。
     * 正しくない UTF-8 は触らずに残し、規則の側で断る（JpText::trim は空にしてしまう）。
     */
    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (array_keys(self::LABELS) as $field) {
            $value = $this->input($field);

            if (is_string($value) && mb_check_encoding($value, 'UTF-8')) {
                $value = JpText::trim($value);
                $trimmed[$field] = $value === '' ? null : $value;
            }
        }

        $this->merge($trimmed);
    }

    /**
     * 検証を通った値を、kitchens の 5 列の形にして返す。空の欄は null（消す）。
     *
     * @return array{agreement_version: string|null, agreement_signed_at: string|null, permit_no: string|null, permit_expires_on: string|null, insurance_confirmed_at: string|null}
     */
    public function complianceData(): array
    {
        return [
            'agreement_version' => $this->optional('agreement_version'),
            'agreement_signed_at' => $this->optional('agreement_signed_at'),
            'permit_no' => $this->optional('permit_no'),
            'permit_expires_on' => $this->optional('permit_expires_on'),
            'insurance_confirmed_at' => $this->optional('insurance_confirmed_at'),
        ];
    }

    private function optional(string $field): ?string
    {
        return $this->filled($field) ? $this->string($field)->toString() : null;
    }

    /**
     * 許可の期限は、結んだ日より後。結んだ日が空か、日付の形でなければ比べない（結んだ日の欄の規則が断る）。
     * 'Y-m-d' どうしは字の順がそのまま日の順になる。
     */
    private function afterSignedAt(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $signedAt = $this->input('agreement_signed_at');

            if (! is_string($value) || ! is_string($signedAt) || ! self::isDate($signedAt)) {
                return;
            }

            if ($value <= $signedAt) {
                $fail('営業許可の期限は、取り決めを結んだ日より後にしてください');
            }
        };
    }

    private static function isDate(string $value): bool
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
