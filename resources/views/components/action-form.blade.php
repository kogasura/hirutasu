{{--
  状態を変える操作の form（設計書 §13-3・PRG）。POST と CSRF を必ず付ける。
  submit を渡すと送るボタンを出す。押した瞬間に止めて「送っています」にする（public/js/app.js の actionForm）。
  送っている間は押せない（灰）の形にしない。塗りのまま aria-busy="true" と btn--busy を付ける。幅は変えない。
  JS が読めなくても普通に送れる。

  beside: 送るボタンの横に置く物（運営者の画面の「やめる」のリンクなど）。渡すと、ボタンと一緒に .ops-actions で横に並べる（ops.css）。

  知らせ: notice に名前を渡すと、session の flash 'notice' のうち for が同じ物だけを form の下に出す（<x-notice>）。
--}}
@props(['action', 'submit' => null, 'variant' => 'fill', 'notice' => null])
@php
    // 送っている間の字。<x-confirm-twice> の幅を取る字も同じ（ComponentsTest で確かめる）
    $busyLabel = '送っています';
@endphp
<form method="POST" action="{{ $action }}" x-data="actionForm" x-on:submit="submit" data-busy-label="{{ $busyLabel }}" @if ($submit !== null) data-submit-label="{{ $submit }}" @endif {{ $attributes }}>
    @csrf
    {{ $slot }}
    @if ($submit !== null && isset($beside))
        <div class="ops-actions">
            <x-button type="submit" :variant="$variant" x-bind:aria-busy="busy" x-bind:class="busyClass"><span class="btn__label"><span x-text="submitText">{{ $submit }}</span><span class="btn__sizer" aria-hidden="true">{{ $busyLabel }}</span></span></x-button>
            {{ $beside }}
        </div>
    @elseif ($submit !== null)
        <x-button type="submit" :variant="$variant" x-bind:aria-busy="busy" x-bind:class="busyClass"><span class="btn__label"><span x-text="submitText">{{ $submit }}</span><span class="btn__sizer" aria-hidden="true">{{ $busyLabel }}</span></span></x-button>
    @endif
</form>
@if ($notice !== null)
    <x-notice :for="$notice" />
@endif
