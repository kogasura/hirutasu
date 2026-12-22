<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use Illuminate\Foundation\Http\FormRequest;
use LogicException;

/**
 * メールのリンク（token と email）を確かめる（招待・再設定・設計書 §11-5 の 3・4）。
 * 通らなければ、リンクを開いた画面（GET）に戻す。戻り先は route で決める（Referer に左右されない）。
 */
class LinkCheckRequest extends FormRequest
{
    use NormalizesEmail;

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
            'token' => ['required', 'string', 'max:255'],
            // ASCII の見える字だけ（DB の照合が同じと見る別の字で、回数の数えを避けられないように）
            'email' => ['required', 'string', 'max:254', 'regex:/\A[\x21-\x7E]+\z/'],
        ];
    }

    /** 検証を通った token */
    public function token(): string
    {
        return $this->string('token')->toString();
    }

    /**
     * 戻り先は、送った route に合うリンクの画面。送った token と email（字のときだけ）を query に付ける。
     */
    protected function getRedirectUrl(): string
    {
        $page = match ($this->route()?->getName()) {
            'public.ops.welcome.check', 'public.ops.welcome.store' => 'public.ops.welcome',
            'public.ops.reset.check', 'public.ops.reset.store' => 'public.ops.reset',
            default => throw new LogicException('リンクの画面の route が違います。'),
        };

        $query = array_filter(
            ['token' => $this->input('token'), 'email' => $this->input('email')],
            static fn (mixed $value): bool => is_string($value),
        );

        return route($page, $query);
    }
}
