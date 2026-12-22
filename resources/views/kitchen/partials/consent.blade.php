{{--
  利用の取り決めとプライバシーへの同意のチェック（設計書 §6-2 K-1）。店の登録と、招待を受けてパスワードを決める画面で使う。
  $checked: 前の入力のチェックを戻すか。$newTab: 取り決めを別のタブで開くか（POST で出した画面は、戻ると消えるため）。
--}}
@php
    $bag = $errors ?? null;
    $consentError = $bag instanceof \Illuminate\Support\ViewErrorBag ? $bag->first('consent') : '';
@endphp
<div class="field">
    <label class="label" for="f-consent">
        <input id="f-consent" name="consent" type="checkbox" value="1" required @checked($checked)
            @if ($consentError !== '') aria-invalid="true" aria-describedby="f-consent-err" @endif>
        利用の取り決めとプライバシーに同意します
    </label>
    <x-button variant="text" :href="route('public.kitchen.terms')" :target="$newTab ? '_blank' : null" :rel="$newTab ? 'noopener' : null">利用の取り決めとプライバシー</x-button>
    @if ($consentError !== '')
        <p class="error" id="f-consent-err">＊{{ $consentError }}</p>
    @endif
</div>
