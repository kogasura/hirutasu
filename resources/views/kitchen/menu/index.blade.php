{{-- メニューの一覧（設計書 §6-2 K-5・Q-43・§13-2・D-60）。
     行は写真・品名と値段・右の端の並べ替えの取っ手（≡）だけ（iOS の表の並べ替えの形・D-60）。並びは並び順の小さい順。
     値段の下に 1 日の上限を小さく出す（「上限 N 食」か「上限なし」・E-8）。
     写真・品名・値段は 1 つのリンクで、押すと品目を見る画面（読み上げは「{品名}を直す」）。取っ手はリンクの外に置く。
     出す／休みと写真の口は、品目を見る画面に置く（一覧には置かない・D-60）。休みの品目は値段の横に「休み中」の札を出し、写真を薄く白黒にする（D-54）。
     取っ手を持って上下に動かすと品目が浮き、ほかの品目がよける。離すと新しい順を fetch で黙って送る（menuSort・SortableJS・D-59）。
     保存できなかったときだけ、一覧の上に知らせを出して元の順に戻す。キーボードは取っ手で ↑↓ で動かし、Enter か取っ手を離れたときに送る。
     JS が無いときは取っ手は何もしない。
     写真が無い・止めた・配らない店のときは、同じ大きさの無地の四角に食器の印を置く（$photoUrls[品目の id] が null）。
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
                    <li @class([
                        'menu-item',
                        'menu-item--single' => $single,
                        'menu-item--resting' => $item->is_resting,
                    ]) data-id="{{ $item->id }}">
                        <a class="menu-row" href="{{ route('kitchen.menu.show', ['menuItem' => $item->id]) }}">
                            @if ($photoUrls[$item->id] !== null)
                                <img class="photo menu-thumb" src="{{ $photoUrls[$item->id] }}" alt="" loading="lazy">
                            @else
                                <span class="photo menu-thumb menu-thumb--none" aria-hidden="true"><svg class="ico" aria-hidden="true">
                                        <use href="#i-menu" />
                                    </svg></span>
                            @endif
                            <span class="menu-item__info">
                                <span class="name">{{ $item->name }}</span><span class="sr">を直す</span>
                                <span class="menu-item__price"><span><span class="num">{{ number_format($item->unit_price) }}</span>円</span>
                                    @if ($item->is_resting)
                                        <span class="menu-tag">休み中</span>
                                    @endif
                                </span>
                                <span class="meta">{{ $item->daily_limit === null ? '上限なし' : '上限 ' . $item->daily_limit . ' 食' }}</span>
                            </span>
                        </a>
                        @unless ($single)
                            <button type="button" class="menu-grip" aria-describedby="menu-sort-help" @keydown="nudge" @blur="save"><svg class="ico menu-grip__ico" aria-hidden="true">
                                    <use href="#i-grip" />
                                </svg><span class="sr">{{ $item->name }}を動かす</span></button>
                        @endunless
                    </li>
                @endforeach
            </ul>
            {{-- 取っ手の使い方（読み上げだけ・全部の取っ手から aria-describedby で指す） --}}
            <p class="sr" id="menu-sort-help">指で上下に動かします。キーボードは上下の矢印で動かし、Enter で保存します</p>
            <p class="sr" role="status" x-text="announce"></p>
        </div>
    @endif
@endsection
