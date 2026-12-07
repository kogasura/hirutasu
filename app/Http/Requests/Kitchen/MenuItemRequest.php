<?php

declare(strict_types=1);

namespace App\Http\Requests\Kitchen;

use App\Domain\Menu\DailyLimit;
use App\Domain\Text\JpText;
use App\Http\Requests\Kitchen\Concerns\ChecksMenuPhoto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * 品目の追加と直しの入力（設計書 §6-2 K-5）。
 * 品名は前後の空白を落として 1〜50 字・1 行。値段は円の整数（税込）で 0〜100,000。
 * 1 日の上限（daily_limit・D-65・E-5）は空（"" か null）で上限なし、0〜DailyLimit::MAX の整数。送られないとき（前の版の画面から送った）は、
 * 直すなら今の上限を変えず、足すなら上限なし（item() に daily_limit のキーを入れない）。
 * 税の区分は受けない（送られても validated() に入れない）。足すときは飲食料品に固定し、直すときは今の区分を保つ（MenuService・D-56）。
 * 並び順はここで受けない（一覧で動かして決める・MenuOrderRequest・ユーザーの決定 2026-12-06）。
 * 足すときだけ写真（photo）を受ける（無くてよい・検査は写真を上げる口と同じ ChecksMenuPhoto・K-7）。直すときの写真は弁当を直す画面の写真の口で送る。
 * 写真を送ったのにほかの欄で断ったときは、写真は戻せないので、写真の欄に「写真を選び直してください」と出す。
 * 店の id は受けない（店は文脈で決まる・§11-1）。
 */
final class MenuItemRequest extends FormRequest
{
    use ChecksMenuPhoto;

    /** 品名の長さ */
    private const int NAME_MAX = 50;

    /** 1 行の名前で断る字（制御文字・行と段落の区切り・向きの上書き）。ZWJ は絵文字に要るので通す。 */
    private const string NAME_FORBIDDEN = '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            // 改行・タブ・行の区切り・向きの上書きは断る（1 行の品名にする）
            'name' => ['required', 'string', 'max:'.self::NAME_MAX, 'not_regex:'.self::NAME_FORBIDDEN],
            // 符号・小数・空白を通さないように、数字だけかを先に見る
            'unit_price' => ['required', 'regex:/\A[0-9]+\z/', 'numeric', 'between:0,100000'],
            'daily_limit' => ['nullable', 'regex:/\A[0-9]+\z/', 'numeric', 'between:0,'.DailyLimit::MAX],
        ];

        if ($this->adding()) {
            $rules['photo'] = self::photoRules('nullable');
        }

        return $rules;
    }

    /**
     * 足すときに写真を送ったのに、ほかの欄だけで断るなら、写真を選び直すように写真の欄にも出す（ファイルは戻せない）。
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $errors = $validator->errors();

                if ($this->adding() && $this->file('photo') instanceof UploadedFile && $errors->isNotEmpty() && ! $errors->has('photo')) {
                    $errors->add('photo', '写真を選び直してください');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $limit = '上限は 0〜'.DailyLimit::MAX.' の整数で選んでください';

        return [
            'name.required' => '品名を入れてください',
            'name.string' => '品名を入れてください',
            'name.max' => '品名は '.self::NAME_MAX.' 字までにしてください',
            'name.not_regex' => '品名に使えない字が入っています',
            'unit_price.required' => '値段を入れてください',
            'unit_price.regex' => '値段は 0〜100,000 円の整数で入れてください',
            'unit_price.numeric' => '値段は 0〜100,000 円の整数で入れてください',
            'unit_price.between' => '値段は 0〜100,000 円の整数で入れてください',
            'daily_limit.regex' => $limit,
            'daily_limit.numeric' => $limit,
            'daily_limit.between' => $limit,
            ...self::photoMessages(),
        ];
    }

    /**
     * 検証を通った値。daily_limit のキーは送られたときだけ入れる（null は上限なし）。
     *
     * @return array{name: string, unit_price: int, daily_limit?: int|null}
     */
    public function item(): array
    {
        $item = [
            'name' => $this->string('name')->toString(),
            'unit_price' => $this->integer('unit_price'),
        ];

        if ($this->has('daily_limit')) {
            $item['daily_limit'] = $this->filled('daily_limit') ? $this->integer('daily_limit') : null;
        }

        return $item;
    }

    /**
     * 足すときに送られた写真の中身（作り直す前）。送られていなければ null。直すときはいつも null。
     */
    public function photo(): ?string
    {
        return $this->adding() ? $this->sentPhoto() : null;
    }

    /**
     * 足す口（POST /kitchen/menu）か。
     */
    private function adding(): bool
    {
        return $this->routeIs('kitchen.menu.store');
    }

    /**
     * 品名の前後の空白を落とす。値段と上限は全角の数字と桁の区切り（, ，）を直してから見る（上限は何も残らなければ空）。
     */
    protected function prepareForValidation(): void
    {
        $merge = [];

        $name = $this->input('name');
        if (is_string($name)) {
            $merge['name'] = JpText::trim($name);
        }

        $price = $this->input('unit_price');
        if (is_string($price)) {
            $merge['unit_price'] = self::digits($price);
        }

        $limit = $this->input('daily_limit');
        if (is_string($limit)) {
            $limit = self::digits($limit);
            $merge['daily_limit'] = $limit === '' ? null : $limit;
        }

        $this->merge($merge);
    }

    /**
     * 全角の数字を半角にし、前後の空白を落とす。桁の区切りは 3 桁ごとの形（1,200・1,000,000）のときだけ落とす。
     * それ以外の位置の区切り（1,2,3 など）は残して、数字の検査で断る。
     */
    private static function digits(string $value): string
    {
        $value = str_replace('，', ',', mb_convert_kana(JpText::trim($value), 'n', 'UTF-8'));

        return preg_match('/\A[1-9][0-9]{0,2}(,[0-9]{3})+\z/', $value) === 1 ? str_replace(',', '', $value) : $value;
    }
}
