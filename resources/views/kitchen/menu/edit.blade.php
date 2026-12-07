{{-- 弁当を足す・弁当を編集する（設計書 §6-2 K-5・K-7・§13-2・見本 hirutasu-vendor.html の「弁当を直す」）。
     $item が null なら足す（POST）。戻るは一覧。いちばん上に写真の枠（無ければ「写真を入れる」）。
       枠は隠した file の入力の label で、押すとすぐ写真を選べる。選ぶとブラウザで縮めて枠に見せるだけ（photoPreview）。
       品名と値段と一緒に「保存する」で送る（写真は無くてよい）。保存すると一覧へ戻る。
     $item があれば編集する（PUT）。品目を見る画面（kitchen.menu.show）の「編集する」から開く。戻るのリンクと「やめる」は見る画面へ。
       品名と値段だけを置く。写真・出す／休み・消す口は見る画面に置く。保存すると見る画面へ戻る。誤りのときはこの画面へ戻す（MenuItemRequest）。
     値段は配送料を含めた税込の値段を入れる（ⓘ で伝える・ユーザーの決定 2026-12-05）。
     税の区分の欄は置かない（飲食料品に固定。直すときは今の区分を保つ・D-56）。
     並び順の欄は置かない（一覧で動かして決める。足した品目はいちばん下・ユーザーの決定 2026-12-06）。 --}}
@extends('layouts.kitchen')

@php
    $heading = $item === null ? '弁当を足す' : '弁当を編集';
    $photoError = $errors->first('photo');
@endphp

@section('title', $heading)
@section('heading', $heading)
@if ($item === null)
    @section('back_url', route('kitchen.menu'))
    @section('back_label', 'メニュー')
@else
    @section('back_url', route('kitchen.menu.show', ['menuItem' => $item->id]))
    @section('back_label', $item->name)
@endif

@section('content')
    <x-action-form :action="$item === null ? route('kitchen.menu.store') : route('kitchen.menu.update', ['menuItem' => $item->id])" submit="保存する" :enctype="$item === null ? 'multipart/form-data' : null" class="content">
        @if ($item !== null)
            @method('PUT')
        @else
            <div class="field" x-data="photoPreview">
                <label class="menu-pic menu-pic--lg"><input class="sr" type="file" id="f-photo" name="photo" accept="image/*" x-on:change="pick" @if ($photoError !== '') aria-invalid="true" aria-describedby="f-photo-err" @endif>
                    <template x-if="chosen">
                        <img class="photo photo--lg" x-bind:src="preview" alt="選んだ写真（押すと選び直せます）">
                    </template>
                    <span class="photo photo--lg menu-pic__empty" x-show="empty"><svg class="ico" aria-hidden="true">
                            <use href="#i-camera" />
                        </svg><span x-text="emptyLabel">写真を入れる</span></span>
                </label>
                @if ($photoError !== '')
                    <p class="error" id="f-photo-err">＊{{ $photoError }}</p>
                @endif
            </div>
        @endif
        <x-field name="name" label="品名" :value="$item?->name" required autocomplete="off" />
        <x-field name="unit_price" label="値段（円・税込）" :value="$item?->unit_price" required inputmode="numeric" autocomplete="off" tip="配送料を含めた値段（税込）を入れてください" tip-label="値段のこと" />
    </x-action-form>

    @if ($item !== null)
        <x-button variant="outline" :href="route('kitchen.menu.show', ['menuItem' => $item->id])">やめる</x-button>
    @endif
@endsection
