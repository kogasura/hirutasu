<?php

declare(strict_types=1);

namespace App\Http\Requests\Guest;

use Closure;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * 注文者の注文の作成（G-2・設計書 §6-3・§6-5・M3 の計画 PR-8）。
 * 形: service_date=Y-m-d・qty[品目の id]=数・consent_version=承諾の文の版。
 * メニューの画面は全部の品目の数を送る（0 は「選んでいない」・空も 0）。数は 0〜99。1 以上の品目が 1〜20 種類。
 * 品目がその店のその日の物かと、日が受付中かは OrderPlacement が QR の店で確かめる。
 * お弁当の日の id と店の id は受けない（店は QR から決める・§11-1）。
 * 承諾の版は、送った画面の版が今の版（config の hirutasu.consent.guest_notice_version）と同じときだけ通す。
 * 誤りはメニューへ戻し（直前の URL。それが無ければ、送った日を選んだメニュー）、数の誤りは品目の下に出す（見本 m5）。
 */
final class OrderRequest extends FormRequest
{
    /** 1 回の品目の種類（§6-5） */
    public const int MAX_KINDS = 20;

    /** 1 品目の数（D-37） */
    public const int MAX_QUANTITY = 99;

    /** 承諾の版が今の版でないとき（ほかの承諾の版の誤りも同じ文） */
    private const string CONSENT_MESSAGE = '内容を確かめて、もう一度「決済へ」を押してください';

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
            'service_date' => ['required', 'string', 'date_format:Y-m-d'],
            'qty' => ['required', 'array'],
            // 数字だけ（頭の 0 も許す。欄の初めの 0 に打ち足した '05' を 5 と読む）。値は numeric で比べる
            'qty.*' => ['nullable', 'regex:/\A[0-9]+\z/', 'numeric', 'min:0', 'max:'.self::MAX_QUANTITY],
            'consent_version' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== config('hirutasu.consent.guest_notice_version')) {
                    $fail(self::CONSENT_MESSAGE);
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        // 項目だけの鍵は、その項目のどの規則にも当たる。qty は 'qty.*' の文が 'qty' にも当たるので規則ごとに書く
        return [
            'service_date' => 'お弁当の日を選び直してください',
            'qty.required' => 'お弁当の数を入れてください',
            'qty.array' => 'お弁当の数を入れてください',
            'qty.*.regex' => '1〜'.self::MAX_QUANTITY.' で入れてください',
            'qty.*.numeric' => '1〜'.self::MAX_QUANTITY.' で入れてください',
            'qty.*.min' => '1〜'.self::MAX_QUANTITY.' で入れてください',
            'qty.*.max' => '1〜'.self::MAX_QUANTITY.' で入れてください',
            'consent_version' => self::CONSENT_MESSAGE,
        ];
    }

    /**
     * 品目の鍵が正の整数か、選んだ品目が 1〜20 種類かを見る。
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach (array_keys($this->rawQuantities()) as $itemId) {
                if (! is_int($itemId) || $itemId < 1) {
                    $validator->errors()->add('qty', 'お弁当を選び直してください');

                    return;
                }
            }

            $kinds = count($this->quantities());

            if ($kinds === 0) {
                $validator->errors()->add('qty', 'お弁当の数を入れてください');
            } elseif ($kinds > self::MAX_KINDS) {
                $validator->errors()->add('qty', '1 回に '.self::MAX_KINDS.' 種類までです');
            }
        }];
    }

    /**
     * 誤りの戻り先。ふだんは直前の URL（Referer か session）。どちらも無ければ / でなく、その QR のメニューへ戻す
     * （送った日の形が正しければその日を選ぶ）。開けない QR はここへ来る前に 404 にしている（OrderController）。
     */
    protected function getRedirectUrl(): string
    {
        $token = $this->route('token');
        $date = $this->input('service_date');
        $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        $query = $parsed !== false && $parsed->format('Y-m-d') === $date ? ['date' => $date] : [];

        return $this->redirector->getUrlGenerator()->previous(route('public.guest.menu', ['token' => is_string($token) ? $token : '', ...$query]));
    }

    /** お弁当の日（JST の 'Y-m-d'） */
    public function serviceDate(): string
    {
        return $this->string('service_date')->toString();
    }

    public function consentVersion(): string
    {
        return $this->string('consent_version')->toString();
    }

    /**
     * 選んだ品目（品目の id => 数・数は 1〜99）。0 と空は除く。
     *
     * @return array<int, int>
     */
    public function quantities(): array
    {
        $quantities = [];

        foreach ($this->rawQuantities() as $itemId => $quantity) {
            if (is_int($itemId) && is_numeric($quantity) && (int) $quantity > 0) {
                $quantities[$itemId] = (int) $quantity;
            }
        }

        return $quantities;
    }

    /**
     * @return array<mixed>
     */
    private function rawQuantities(): array
    {
        $quantities = $this->input('qty');

        return is_array($quantities) ? $quantities : [];
    }
}
