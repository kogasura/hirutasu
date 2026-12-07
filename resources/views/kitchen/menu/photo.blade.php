{{-- 品目の写真（設計書 §6-2 K-7・§13-3・見本 page-menu.html の「品目を直す」の写真の欄）。
     1 品目 1 枚。選ぶとブラウザで長い辺 1200px の JPEG に縮めて、そのまま送る（public/js/app.js の photoPicker）。
     JS が動かないときは「保存する」で送る（サーバーが作り直すので、1MB までの JPEG なら送れる）。
     写真は配信の URL（/p/<publicKey>.jpg）で見せる。運営が止めた写真と、配らない店（止めた店・差し戻し）の写真は、そのことだけを出す。
     消すのは 2 回押す（<x-confirm-twice>）。 --}}
@extends('layouts.kitchen')

@php
    $photoError = $errors->first('photo');
    $pickLabel = $image === null ? '写真を入れる' : '写真を替える';
@endphp

@section('title', '写真')
@section('heading', '写真')
@section('shopname', $item->name)
{{-- 添え字は品目の名前なので、店の名前のメニュー（ログアウト）にしない --}}
@section('shopname_plain', '1')
@section('back_url', route('kitchen.menu.edit', ['menuItem' => $item->id]))
@section('back_label', '弁当を直す')

@section('content')
    @if ($image !== null && $image->disabled_at !== null)
        <p class="lead">この写真は止めています</p>
    @elseif ($image !== null && !$served)
        <p class="lead">いまは配っていません</p>
    @elseif ($image !== null)
        <img class="photo photo--lg" src="{{ route('public.photo', ['token' => $image->public_key]) }}" alt="いまの写真（{{ $item->name }}）">
    @endif

    <x-action-form :action="route('kitchen.menu.photo.store', ['menuItem' => $item->id])" notice="menu-photo" enctype="multipart/form-data" class="content">
        <div class="field" x-data="photoPicker">
            <label class="btn btn--outline menu-file"><input class="sr" type="file" id="f-photo" name="photo" accept="image/*" required x-on:change="pick" @if ($photoError !== '') aria-invalid="true" aria-describedby="f-photo-err" @endif><svg class="ico ico--sm" aria-hidden="true">
                    <use href="#i-camera" />
                </svg>{{ $pickLabel }}</label>
            @if ($photoError !== '')
                <p class="error" id="f-photo-err">＊{{ $photoError }}</p>
            @endif
        </div>
        <x-button type="submit" x-show="fallback" data-submit-fallback>保存する</x-button>
    </x-action-form>

    @if ($removable)
        <x-confirm-twice :action="route('kitchen.menu.photo.destroy', ['menuItem' => $item->id])" label="写真を消す" confirm="もう一度押すと消します" variant="outline">
            @method('DELETE')
        </x-confirm-twice>
    @endif
@endsection
