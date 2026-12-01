{{--
  状態を変える操作の form（設計書 §13-3・PRG）。POST と CSRF を必ず付ける。
  submit を渡すと送るボタンを出す。押した瞬間に止めて「送っています」にする（public/js/app.js の actionForm）。
  送っている間は押せない（灰）の形にしない。塗りのまま aria-busy="true" と btn--busy を付ける。幅は変えない。
  JS が読めなくても普通に送れる。

  知らせ: notice に名前を渡すと、session の flash 'notice' のうち for が同じ物だけを form の下に出す。
    形: ['for' => 名前, 'text' => 字, 'undo' => 取り消しの POST の URL か null, 'tone' => 'ok'|'quiet'|'alert']
    「取り消す」は undo があるときだけ出す。flash なので出るのは次の 1 回だけ（最後に押した 1 つだけを取り消せる）。
    読み込んだときに知らせへフォーカスを移し、読み上げさせる（tabindex="-1"・app.js の flashNotice）。
--}}
@props(['action', 'submit' => null, 'variant' => 'fill', 'notice' => null])
@php
    // 送っている間の字。<x-confirm-twice> の幅を取る字も同じ（ComponentsTest で確かめる）
    $busyLabel = '送っています';
    $flash = $notice !== null ? session('notice') : null;
    $shown = null;
    if (is_array($flash) && ($flash['for'] ?? null) === $notice && is_string($flash['text'] ?? null)) {
        $tone = $flash['tone'] ?? 'ok';
        $shown = [
            'text' => $flash['text'],
            'undo' => is_string($flash['undo'] ?? null) ? $flash['undo'] : null,
            'tone' => in_array($tone, ['ok', 'quiet', 'alert'], true) ? $tone : 'ok',
        ];
    }
@endphp
<form method="POST" action="{{ $action }}" x-data="actionForm" x-on:submit="submit" data-busy-label="{{ $busyLabel }}" @if ($submit !== null) data-submit-label="{{ $submit }}" @endif {{ $attributes }}>
    @csrf
    {{ $slot }}
    @if ($submit !== null)
        <x-button type="submit" :variant="$variant" x-bind:aria-busy="busy" x-bind:class="busyClass"><span class="btn__label"><span x-text="submitText">{{ $submit }}</span><span class="btn__sizer" aria-hidden="true">{{ $busyLabel }}</span></span></x-button>
    @endif
</form>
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
        @if ($shown['undo'] !== null)
            <form method="POST" action="{{ $shown['undo'] }}" x-data="actionForm" x-on:submit="submit">
                @csrf
                <x-button type="submit" variant="text">取り消す</x-button>
            </form>
        @endif
    </div>
@endif
