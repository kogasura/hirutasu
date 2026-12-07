{{-- 弁当を足す・弁当を直す（設計書 §6-2 K-5・§13-2・見本 hirutasu-vendor.html の「弁当を直す」）。
     $item が null なら足す（POST）、あれば直す（PUT）と消す（DELETE・2 回押す・soft delete）。
     直すときは、いちばん上に写真（無ければ「写真を入れる」の枠）を出し、押すと写真の画面（K-7）。
     保存の form の下（「ほかの操作」の上）に品目の出す／休み（<x-toggle-form>・Q-43）。切り替えるとすぐ送り、この画面に戻って知らせを出す
     （一覧からは外した・D-60）。書きかけの品名と値段が切り替えで黙って消えないように、保存の form より下に置く。
     消す口は押しまちがえないように、いちばん下の「ほかの操作」を開いたときだけ出す（ユーザーの決定 2026-12-05）。
     値段は配送料を含めた税込の値段を入れる（ⓘ で伝える・ユーザーの決定 2026-12-05）。
     税の区分の欄は置かない（飲食料品に固定。直すときは今の区分を保つ・D-56）。
     並び順の欄は置かない（一覧で動かして決める。足した品目はいちばん下・ユーザーの決定 2026-12-06）。 --}}
@extends('layouts.kitchen')

@php
    $heading = $item === null ? '弁当を足す' : '弁当を直す';
@endphp

@section('title', $heading)
@section('heading', $heading)
@section('back_url', route('kitchen.menu'))
@section('back_label', 'メニュー')

@section('content')
    @if ($item !== null)
        <a class="menu-pic menu-pic--lg" href="{{ route('kitchen.menu.photo', ['menuItem' => $item->id]) }}">
            @if ($photoUrl !== null)
                <img class="photo photo--lg" src="{{ $photoUrl }}" alt="{{ $item->name }}の写真（押すと替えられます）">
            @else
                <span class="photo photo--lg menu-pic__empty"><svg class="ico" aria-hidden="true">
                        <use href="#i-camera" />
                    </svg>写真を入れる</span>
            @endif
        </a>
    @endif

    <x-action-form :action="$item === null ? route('kitchen.menu.store') : route('kitchen.menu.update', ['menuItem' => $item->id])" submit="保存する" class="content">
        @if ($item !== null)
            @method('PUT')
        @endif
        <x-field name="name" label="品名" :value="$item?->name" required autocomplete="off" />
        <x-field name="unit_price" label="値段（円・税込）" :value="$item?->unit_price" required inputmode="numeric" autocomplete="off" tip="配送料を含めた値段（税込）を入れてください" tip-label="値段のこと" />
    </x-action-form>

    @if ($item !== null)
        <x-toggle-form :action="route('kitchen.menu.rest', ['menuItem' => $item->id])" name="serve" :label="$item->name . 'を出す'" :checked="!$item->is_resting" :notice="'menu-serve-' . $item->id" />
        <details class="menu-more">
            <summary>ほかの操作<svg class="ico ico--sm" aria-hidden="true">
                    <use href="#i-chevron" />
                </svg></summary>
            <x-confirm-twice :action="route('kitchen.menu.destroy', ['menuItem' => $item->id])" label="この弁当を消す" confirm="もう一度押すと消します" variant="outline">
                @method('DELETE')
            </x-confirm-twice>
        </details>
    @endif
@endsection
