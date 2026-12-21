{{--
    紐づける画面（ops/sites/link・ops/kitchens/link）の、1 つを選んで「紐づけて QR を出す」form（admin-design QR-1〜QR-3・見本 Link・LinkSite）。
    選ぶ物は radio の並び（1 行 44px）。初めは選ばない（押し違いで QR を出さない）。断って戻ったときは、選んだ物を選んだままにする。
    エラーは並びの下に「＊」で出し、fieldset の aria-describedby で結ぶ。送るボタンの横に「やめる」。
    渡す物: $action（POST の先）・$name（kitchen_id か site_id）・$legend（並びの名前）・$choices（id → 字）・$cancelUrl
--}}
@php
    $error = $errors->first($name);
    $current = old($name);
    $current = is_scalar($current) ? (string) $current : '';
    $errorId = 'f-' . $name . '-err';
@endphp
<x-action-form :action="$action" submit="紐づけて QR を出す" class="content">
    <fieldset class="ops-choices" @if ($error !== '') aria-describedby="{{ $errorId }}" @endif>
        <legend class="label">{{ $legend }}</legend>
        @foreach ($choices as $id => $label)
            <label class="ops-choice"><input type="radio" name="{{ $name }}" value="{{ $id }}" required @checked($current === (string) $id)>{{ $label }}</label>
        @endforeach
        @if ($error !== '')
            <p class="error" id="{{ $errorId }}">＊{{ $error }}</p>
        @endif
    </fieldset>
    <x-slot:beside>
        <x-button :href="$cancelUrl" variant="text">やめる</x-button>
    </x-slot:beside>
</x-action-form>
