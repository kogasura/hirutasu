{{--
  PRG の後の知らせ（設計書 §13-3）。session の flash 'notice' のうち for が同じ物だけを出す。<x-action-form notice="…"> もこれを使う。
    形: ['for' => 名前, 'text' => 字, 'undo' => 取り消しの POST の URL か null, 'tone' => 'ok'|'quiet'|'alert']
    「取り消す」は undo があるときだけ出す。flash なので出るのは次の 1 回だけ（最後に押した 1 つだけを取り消せる）。
    読み込んだときに知らせへフォーカスを移し、読み上げさせる（tabindex="-1"・app.js の flashNotice）。
  form の外に知らせだけを出したいとき（お店の画面の「お店の情報」のカード）は、これを直に置く。
--}}
@props(['for'])
@php
    $flash = session('notice');
    $shown = null;
    if (is_array($flash) && ($flash['for'] ?? null) === $for && is_string($flash['text'] ?? null)) {
        $tone = $flash['tone'] ?? 'ok';
        $shown = [
            'text' => $flash['text'],
            'undo' => is_string($flash['undo'] ?? null) ? $flash['undo'] : null,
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
        @if ($shown['undo'] !== null)
            <form method="POST" action="{{ $shown['undo'] }}" x-data="actionForm" x-on:submit="submit">
                @csrf
                <x-button type="submit" variant="text">取り消す</x-button>
            </form>
        @endif
    </div>
@endif
