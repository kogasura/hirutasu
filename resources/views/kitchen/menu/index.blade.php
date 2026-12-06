{{-- メニューの一覧（設計書 §6-2 K-5・Q-43・§13-2・見本 hirutasu-vendor.html の「メニューの一覧」と「空のとき」）。
     品目ごとに写真・値段・出す／休み（<x-toggle-form>）・直すへの口と、並べ替えの取っ手・↑↓。並びは並び順の小さい順。
     行は全部の幅で 2 段（上: 写真・品名と値段・出す／休み／下: 取っ手・↑・↓・直す）。品名の欄を広く取る（320px でも 6 字より多く）。
     取っ手を指で押して上下に動かすと、品目がその場で入れ替わり、離すと隠した form で新しい順を送る（menuSort・ユーザーの決定 2026-12-06）。
     キーボードは取っ手で ↑↓ で動かし、Enter で送る。JS が無いときは取っ手は何もしない。
     ↑↓ のボタンはいつも出す（ユーザーの決定 2026-12-06）。小さな form で 1 つ動かし（JS が無くても動く）、その品目の所へ戻る。
     戻る URL は #menu-move-{id}。その id を押した向きのボタンに付けるので、ブラウザがそこまで動かしてフォーカスも置く（続けて押せるように・JS が無くても）。
     autofocus と JS の focus() は使わない（# の行き先へのフォーカスが後から上書きする・HTML の決まり）。
     知らせはその品目の ↑↓ の下に出して、ボタンから aria-describedby で指す。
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
                    @php
                        // ↑↓ で動かした直後の品目だけ、ブラウザが # で動かしてフォーカスを置く所を決める。
                        // 戻り先（#menu-move-{id}）を付ける所: 押した向きのボタン。端へ着いてそのボタンが無ければもう一方。
                        // 品目が 1 つでボタンが両方とも無いときは知らせ（tabindex="-1" でフォーカスを置けるようにする）
                        $focus = match (true) {
                            $moved === null || $moved['id'] !== $item->id => null,
                            $loop->first && $loop->last => 'note',
                            ($moved['up'] && !$loop->first) || $loop->last => 'up',
                            default => 'down',
                        };
                        $moveNote = 'menu-move-note-' . $item->id;
                    @endphp
                    <li class="menu-item" id="menu-item-{{ $item->id }}" data-id="{{ $item->id }}">
                        <div class="menu-item__main">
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
                        </div>
                        <div class="menu-item__order">
                            <button type="button" class="menu-grip" aria-describedby="menu-sort-help" @pointerdown="grab" @pointermove="drag" @pointerup="drop" @pointercancel="cancel" @keydown="nudge" @blur="leave"><svg class="ico" aria-hidden="true">
                                    <use href="#i-move" />
                                </svg><span class="sr">{{ $item->name }}を動かす</span></button>
                            {{-- いちばん上の ↑ と、いちばん下の ↓ は出さず、同じ大きさの空きを置く（押しても何も起きないボタンを見せない・↓ の位置を全部の行でそろえる） --}}
                            <x-action-form :action="route('kitchen.menu.move', ['menuItem' => $item->id])" class="menu-steps">
                                @if ($loop->first)
                                    <span class="menu-step menu-step--none" aria-hidden="true"></span>
                                @else
                                    <button type="submit" class="menu-step" name="direction" value="up" @if ($focus === 'up') id="menu-move-{{ $item->id }}" aria-describedby="{{ $moveNote }}" @endif><svg class="ico" aria-hidden="true">
                                            <use href="#i-up" />
                                        </svg><span class="sr">{{ $item->name }}を上へ</span></button>
                                @endif
                                @if ($loop->last)
                                    <span class="menu-step menu-step--none" aria-hidden="true"></span>
                                @else
                                    <button type="submit" class="menu-step" name="direction" value="down" @if ($focus === 'down') id="menu-move-{{ $item->id }}" aria-describedby="{{ $moveNote }}" @endif><svg class="ico" aria-hidden="true">
                                            <use href="#i-down" />
                                        </svg><span class="sr">{{ $item->name }}を下へ</span></button>
                                @endif
                            </x-action-form>
                            <x-button variant="text" class="menu-edit" :href="route('kitchen.menu.edit', ['menuItem' => $item->id])">直す<span class="sr">（{{ $item->name }}）</span></x-button>
                        </div>
                        {{-- ↑↓ で動かした知らせ（flash 'notice' の for が MOVE_NOTICE＋id）。見た目は flash-notice と同じ。
                             読み込みでフォーカスを取らない（フォーカスは押したボタンに置き、ボタンから aria-describedby で指す） --}}
                        @if ($moved !== null && $moved['id'] === $item->id)
                            <div @class(['notice', 'notice--quiet' => $moved['tone'] === 'quiet']) role="status" @if ($focus === 'note') id="menu-move-{{ $item->id }}" tabindex="-1" @else id="{{ $moveNote }}" @endif>
                                @if ($moved['tone'] === 'ok')
                                    <svg class="ico ok" aria-hidden="true">
                                        <use href="#i-check" />
                                    </svg>
                                @endif
                                <span class="grow">{{ $moved['text'] }}</span>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            {{-- 取っ手の使い方（読み上げだけ・全部の取っ手から aria-describedby で指す） --}}
            <p class="sr" id="menu-sort-help">指で上下に動かします。キーボードは上下の矢印で動かし、Enter で保存します。上へ・下へのボタンでも動かせます</p>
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
