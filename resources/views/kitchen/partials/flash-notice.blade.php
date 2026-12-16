{{--
    お客さんの完了画面（g/order）で、form の無い所に出す知らせ（弁当屋の画面は <x-toast>・D-77）。session の flash 'notice' のうち for が $for と同じ物だけを出す。
    見た目と tone の扱いは <x-action-form> の知らせと同じ（'ok'|'quiet'|'alert'・ほかは 'ok'）。「取り消す」は出さない。
    渡す物: $for
--}}
@php
    $flash = session('notice');
    $shown = null;
    if (is_array($flash) && ($flash['for'] ?? null) === $for && is_string($flash['text'] ?? null)) {
        $tone = $flash['tone'] ?? 'ok';
        $shown = [
            'text' => $flash['text'],
            'tone' => in_array($tone, ['ok', 'quiet', 'alert'], true) ? $tone : 'ok',
        ];
    }
@endphp
@if ($shown !== null)
    <div @class([
        'notice',
        'notice--quiet' => $shown['tone'] === 'quiet',
        'notice--alert' => $shown['tone'] === 'alert',
    ]) role="status" tabindex="-1" x-data="flashNotice">
        @if ($shown['tone'] === 'ok')
            <svg class="ico ok" aria-hidden="true">
                <use href="#i-check" />
            </svg>
        @endif
        <span class="grow">{{ $shown['text'] }}</span>
    </div>
@endif
