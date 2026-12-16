{{--
  弁当屋の画面の知らせ（設計書 §13-3・D-77）。layouts.kitchen に 1 つだけ置き、session の flash 'notice'（形は <x-notice> と同じ）を、
  下のナビのすぐ上に出す。for は見ない（どの画面で押した物も同じ所に出す）。運営者とお客さんの画面は <x-notice> のまま。
  ok と quiet は 4 秒で消える。alert は「閉じる」を押すまで残す。undo があれば「取り消す」を出す。
  読み上げは、読み込んだ後に role="status" へ字を入れて行う（フォーカスは移さない。移すと画面がそこへ動く）。
  動きは public/js/app.js の toast。JS が読めなければ、消えずに出たままになる。
--}}
@php
    $flash = session('notice');
    $text = is_array($flash) && is_string($flash['text'] ?? null) ? $flash['text'] : null;
    $tone = is_array($flash) && in_array($flash['tone'] ?? null, ['quiet', 'alert'], true) ? $flash['tone'] : 'ok';
    $undo = is_array($flash) && is_string($flash['undo'] ?? null) ? $flash['undo'] : null;
@endphp
@if ($text !== null)
    <div @class(['toast', 'toast--alert' => $tone === 'alert']) x-data="toast" data-text="{{ $text }}" @if ($tone === 'alert') data-keep @endif x-on:focusin="hold" x-on:focusout="release" x-on:mouseenter="hold" x-on:mouseleave="release">
        <span class="toast__mark toast__mark--{{ $tone }}"><svg class="ico ico--sm" aria-hidden="true">
                <use href="#{{ ['ok' => 'i-check', 'quiet' => 'i-info', 'alert' => 'i-alert'][$tone] }}" />
            </svg></span>
        <span class="grow">{{ $text }}</span>
        @if ($undo !== null)
            <form method="POST" action="{{ $undo }}" x-data="actionForm" x-on:submit="submit">
                @csrf
                <x-button type="submit" variant="text">取り消す</x-button>
            </form>
        @elseif ($tone === 'alert')
            <span hidden x-bind:hidden="closeHidden"><x-button type="button" variant="text" x-on:click="close">閉じる</x-button></span>
        @endif
        <span class="sr" role="status" x-text="announce"></span>
    </div>
@endif
