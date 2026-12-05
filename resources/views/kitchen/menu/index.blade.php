{{-- メニューの一覧（設計書 §6-2 K-5・Q-43・§13-2・見本 hirutasu-vendor.html の「メニューの一覧」と「空のとき」）。
     品目ごとに取っ手・写真・値段・出す／休み（<x-toggle-form>）・直すへの口。並びは並び順の小さい順。
     取っ手を指で押して上下に動かすと、品目がその場で入れ替わり、離すと隠した form で新しい順を送る（menuSort・ユーザーの決定 2026-12-06）。
     キーボードは取っ手で ↑↓ で動かし、Enter で送る。JS が無いときは取っ手は何もしない。
     写真は字と並べて出す（写真と字の両方で分かるように・見本 g-menu.html の menu-pic）。押すと写真の画面（K-7）。
     写真が無い・止めた・配らない店のときは「写真を入れる」の枠を出す（$photoUrls[品目の id] が null）。
     「酒類は出せません」は一覧と弁当の画面からは外した（ユーザーの決定 2026-12-05・取り決めの画面には残す）。 --}}
@extends('layouts.kitchen')

@section('title', 'メニュー')
@section('heading', 'メニュー')
@section('shopname', $shopName)

@section('content')
    @include('kitchen.partials.flash-notice', ['for' => \App\Http\Controllers\Kitchen\MenuController::ORDER_NOTICE])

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

        <div x-data="menuSort">
            <ul class="list" x-ref="list">
                @foreach ($items as $item)
                    <li class="menu-item" data-id="{{ $item->id }}">
                        <button type="button" class="menu-grip" @pointerdown="grab" @pointermove="drag" @pointerup="drop" @pointercancel="cancel" @keydown="nudge" @blur="leave"><svg class="ico" aria-hidden="true">
                                <use href="#i-move" />
                            </svg><span class="sr">{{ $item->name }}を動かす</span></button>
                        <a class="menu-pic" href="{{ route('kitchen.menu.photo', ['menuItem' => $item->id]) }}">
                            @if ($photoUrls[$item->id] !== null)
                                <img class="photo photo--md" src="{{ $photoUrls[$item->id] }}" alt="{{ $item->name }}の写真" loading="lazy">
                            @else
                                <span class="photo photo--md menu-pic__empty"><svg class="ico ico--sm" aria-hidden="true">
                                        <use href="#i-camera" />
                                    </svg>写真を<br>入れる<span class="sr">（{{ $item->name }}）</span></span>
                            @endif
                        </a>
                        <div class="grow">
                            <span class="name">{{ $item->name }}</span>
                            <span class="meta"><span class="num">{{ number_format($item->unit_price) }}</span>円</span>
                            <x-toggle-form :action="route('kitchen.menu.rest', ['menuItem' => $item->id])" name="serve" :label="$item->name . 'を出す'" :checked="!$item->is_resting" :notice="'menu-item-' . $item->id" />
                        </div>
                        <x-button variant="text" :href="route('kitchen.menu.edit', ['menuItem' => $item->id])">直す<span class="sr">（{{ $item->name }}）</span></x-button>
                    </li>
                @endforeach
            </ul>
            <p class="sr" role="status" x-text="announce"></p>
            {{-- 動かした後に送る form。id を新しい順に並べ直すのは menuSort（JS が無ければ送らない） --}}
            <form method="POST" action="{{ route('kitchen.menu.order') }}" x-ref="orderForm" hidden>
                @csrf
                @foreach ($items as $item)
                    <input type="hidden" name="ids[]" value="{{ $item->id }}">
                @endforeach
            </form>
        </div>
    @endif
@endsection
