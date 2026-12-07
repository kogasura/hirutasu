{{-- 弁当を足す・弁当を直す（設計書 §6-2 K-5・K-7・§13-2・見本 hirutasu-vendor.html の「弁当を直す」）。
     $item が null なら足す（POST）、あれば直す（PUT）と消す（DELETE・2 回押す・soft delete）。
     いちばん上に写真の枠（無ければ「写真を入れる」）。枠は隠した file の入力の label で、押すとすぐ写真を選べる（ユーザーの決定 2026-12-07）。
       直すとき: 選ぶとブラウザで縮めて、そのまま送る（public/js/app.js の photoPicker・写真だけの form）。JS が無いときは「写真を保存する」で送る。
         知らせと断る文は枠の下に出す。運営が止めた写真と、配らない店（止めた店・差し戻し）の写真は、そのことだけを出す。
         写真を消す口は「ほかの操作」の中（この弁当を消すの上）。
       足すとき: 選ぶとブラウザで縮めて枠に見せるだけ（photoPreview）。品名と値段と一緒に「保存する」で送る（写真は無くてよい）。
     保存の form の下（「ほかの操作」の上）に品目の出す／休み（<x-toggle-form>・Q-43）。切り替えるとすぐ送り、この画面に戻って知らせを出す
     （一覧からは外した・D-60）。書きかけの品名と値段が切り替えで黙って消えないように、保存の form より下に置く。
     消す口は押しまちがえないように、いちばん下の「ほかの操作」を開いたときだけ出す（ユーザーの決定 2026-12-05）。
     値段は配送料を含めた税込の値段を入れる（ⓘ で伝える・ユーザーの決定 2026-12-05）。
     税の区分の欄は置かない（飲食料品に固定。直すときは今の区分を保つ・D-56）。
     並び順の欄は置かない（一覧で動かして決める。足した品目はいちばん下・ユーザーの決定 2026-12-06）。 --}}
@extends('layouts.kitchen')

@php
    $heading = $item === null ? '弁当を足す' : '弁当を直す';
    $photoError = $errors->first('photo');
@endphp

@section('title', $heading)
@section('heading', $heading)
@section('back_url', route('kitchen.menu'))
@section('back_label', 'メニュー')

@section('content')
    @if ($item !== null)
        <x-action-form :action="route('kitchen.menu.photo.store', ['menuItem' => $item->id])" notice="menu-photo" enctype="multipart/form-data">
            <div class="field" x-data="photoPicker">
                <label class="menu-pic menu-pic--lg"><input class="sr" type="file" id="f-photo" name="photo" accept="image/*" required x-on:change="pick" @if ($photoError !== '') aria-invalid="true" aria-describedby="f-photo-err" @endif>
                    @if ($photoUrl !== null)
                        <img class="photo photo--lg" src="{{ $photoUrl }}" alt="写真を替える">
                    @else
                        <span class="photo photo--lg menu-pic__empty"><svg class="ico" aria-hidden="true">
                                <use href="#i-camera" />
                            </svg>{{ $image === null ? '写真を入れる' : '写真を替える' }}</span>
                    @endif
                </label>
                @if ($image !== null && $image->disabled_at !== null)
                    <p class="lead">この写真は止めています</p>
                @elseif ($image !== null && !$served)
                    <p class="lead">いまは配っていません</p>
                @endif
                @if ($photoError !== '')
                    <p class="error" id="f-photo-err">＊{{ $photoError }}</p>
                @endif
            </div>
            <x-button type="submit" variant="outline" x-show="fallback" data-submit-fallback>写真を保存する</x-button>
        </x-action-form>
    @endif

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
        <x-toggle-form :action="route('kitchen.menu.rest', ['menuItem' => $item->id])" name="serve" :label="$item->name . 'を出す'" :checked="!$item->is_resting" :notice="'menu-serve-' . $item->id" />
        <details class="menu-more">
            <summary>ほかの操作<svg class="ico ico--sm" aria-hidden="true">
                    <use href="#i-chevron" />
                </svg></summary>
            @if ($removable)
                <x-confirm-twice :action="route('kitchen.menu.photo.destroy', ['menuItem' => $item->id])" label="写真を消す" confirm="もう一度押すと消します" variant="outline">
                    @method('DELETE')
                </x-confirm-twice>
            @endif
            <x-confirm-twice :action="route('kitchen.menu.destroy', ['menuItem' => $item->id])" label="この弁当を消す" confirm="もう一度押すと消します" variant="outline">
                @method('DELETE')
            </x-confirm-twice>
        </details>
    @endif
@endsection
