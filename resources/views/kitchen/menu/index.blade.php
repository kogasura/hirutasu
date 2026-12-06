{{-- メニューの一覧（設計書 §6-2 K-5・Q-43・§13-2・見本 hirutasu-vendor.html の「メニューの一覧」と「空のとき」）。
     品目ごとに並べ替えの取っ手・写真・値段・出す／休み（<x-toggle-form>）・直すへの口。並びは並び順の小さい順。
     行は 2 段（左の端に取っ手を 2 段にまたがって置く／上: 写真・品名と値段／下: 出す／休み・直す）。320px でも品名の欄を 6 字より多く取る。
     取っ手を持って上下に動かすと品目が浮き、ほかの品目がよける。離すと新しい順を fetch で黙って送る（menuSort・SortableJS・D-59）。
     保存できなかったときだけ、一覧の上に知らせを出して元の順に戻す。キーボードは取っ手で ↑↓ で動かし、Enter か取っ手を離れたときに送る。
     JS が無いときは取っ手は何もしない。
     写真は字と並べて出す（写真と字の両方で分かるように・見本 g-menu.html の menu-pic）。押すと写真の画面（K-7）。
     写真が無い・止めた・配らない店のときは「写真を入れる」の枠を出す（$photoUrls[品目の id] が null）。
     「酒類は出せません」は一覧と弁当の画面からは外した（ユーザーの決定 2026-12-05・取り決めの画面には残す）。 --}}
@extends('layouts.kitchen')

@section('title', 'メニュー')
@section('heading', 'メニュー')
@section('shopname', $shopName)

@section('content')
    @if ($items->isEmpty())
        <p class="lead">まず、売る弁当を<br>1 つ足しましょう</p>
        <x-button :href="route('kitchen.menu.create')"><svg class="ico" aria-hidden="true">
                <use href="#i-plus" />
            </svg>弁当を足す</x-button>
    @else
        <div class="staterow">
            <p class="lead"><span class="num">{{ $items->count() }}</span>品</p>
            <x-button variant="outline" auto :href="route('kitchen.menu.create')"><svg class="ico ico--sm" aria-hidden="true">
                    <use href="#i-plus" />
                </svg>弁当を足す</x-button>
        </div>

        {{-- 並び順の送り先と CSRF の token は menuSort が読む（fetch の X-CSRF-TOKEN） --}}
        <div class="menu-sort" x-data="menuSort" data-url="{{ route('kitchen.menu.order') }}" data-token="{{ csrf_token() }}">
            {{-- 保存できなかったときだけ出す（入れたときに読み上げる）。419・401 は動かし直しても通らないので、開き直しを促す方（expired）。
                 入れた直後に keepPlace で、見ていた品目の位置を保つ --}}
            <template x-if="failed">
                <div class="notice notice--alert menu-sort-error" role="alert" x-init="keepPlace">
                    <span class="grow">並び順を保存できませんでした。もう一度動かしてください</span>
                </div>
            </template>
            <template x-if="expired">
                <div class="notice notice--alert menu-sort-error" role="alert" x-init="keepPlace">
                    <span class="grow">時間がたったので保存できませんでした。画面を開き直してください</span>
                </div>
            </template>
            {{-- 品目が 1 つのときは動かす先が無いので、取っ手を出さない --}}
            @php($single = $items->count() === 1)
            <ul class="list" x-ref="list">
                @foreach ($items as $item)
                    <li @class(['menu-item', 'menu-item--single' => $single]) id="menu-item-{{ $item->id }}" data-id="{{ $item->id }}">
                        @unless ($single)
                            <button type="button" class="menu-grip" aria-describedby="menu-sort-help" @keydown="nudge" @blur="save"><svg class="ico" aria-hidden="true">
                                    <use href="#i-move" />
                                </svg><span class="sr">{{ $item->name }}を動かす</span></button>
                        @endunless
                        <a class="menu-pic" href="{{ route('kitchen.menu.photo', ['menuItem' => $item->id]) }}">
                            @if ($photoUrls[$item->id] !== null)
                                <img class="photo photo--md" src="{{ $photoUrls[$item->id] }}" alt="{{ $item->name }}の写真" loading="lazy">
                            @else
                                <span class="photo photo--md menu-pic__empty"><svg class="ico ico--sm" aria-hidden="true">
                                        <use href="#i-camera" />
                                    </svg>写真を<br>入れる<span class="sr">（{{ $item->name }}）</span></span>
                            @endif
                        </a>
                        <div class="menu-item__info">
                            <span class="name">{{ $item->name }}</span>
                            <span class="meta"><span class="num">{{ number_format($item->unit_price) }}</span>円</span>
                        </div>
                        <x-toggle-form class="menu-item__serve" :action="route('kitchen.menu.rest', ['menuItem' => $item->id])" name="serve" :label="$item->name . 'を出す'" :checked="!$item->is_resting" :notice="'menu-item-' . $item->id" />
                        <x-button variant="text" class="menu-edit" :href="route('kitchen.menu.edit', ['menuItem' => $item->id])">直す<span class="sr">（{{ $item->name }}）</span></x-button>
                    </li>
                @endforeach
            </ul>
            {{-- 取っ手の使い方（読み上げだけ・全部の取っ手から aria-describedby で指す） --}}
            <p class="sr" id="menu-sort-help">指で上下に動かします。キーボードは上下の矢印で動かし、Enter で保存します</p>
            <p class="sr" role="status" x-text="announce"></p>
        </div>
    @endif
@endsection
