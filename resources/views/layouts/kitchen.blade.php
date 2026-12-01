{{--
    弁当屋（kitchen）の画面の骨。見本 g-*.html の appbar の形。骨は layouts.guest と同じなので、それを使う。
    @section('title')・@section('heading') の見出し・@section('shopname') の店の名前・@section('content') の中身。
    戻るのある画面は @section('back_url') と @section('back_label') を足す（戻るの下に見出し）。

    下のナビ（見本の 3 列の tabbar・D-41）は、オーナーの組の route（kitchen.*）でだけ出す。1 番目はホーム。
    明日の数はナビに置かない（ホームの「次のお弁当の日」から行く）。
    はじめの情報（kitchen.setup*）は登録の流れの途中なので出さない（見本 g-entry.html の entry-profile に合わせる）。
    ほかの行き先は route があるときだけ出す（無い route へのリンクを置かない）。
--}}
@extends('layouts.guest')

@section('body')
    @parent
    @if (request()->routeIs('kitchen.*') && !request()->routeIs('kitchen.setup', 'kitchen.setup.*'))
        {{-- 整形の道具は長い行を折らない設定（tools/format/format.sh）なので、この PHP の塊を 1 行に詰めて読みにくくする。折らせない --}}
        {{-- blade-formatter-disable --}}
        @php
            $tabs = array_filter([
                ['route' => 'kitchen.home', 'label' => 'ホーム', 'icon' => 'i-today'],
                ['route' => 'kitchen.menu', 'label' => 'メニュー', 'icon' => 'i-menu'],
                ['route' => 'kitchen.shop', 'label' => 'お店', 'icon' => 'i-store'],
            ], fn (array $tab): bool => \Illuminate\Support\Facades\Route::has($tab['route']));
        @endphp
        {{-- blade-formatter-enable --}}
        <nav class="tabbar" aria-label="弁当屋のナビ">
            @foreach ($tabs as $tab)
                <a href="{{ route($tab['route']) }}" @if (request()->routeIs($tab['route'], $tab['route'] . '.*')) aria-current="page" @endif><svg class="ico" aria-hidden="true">
                        <use href="#{{ $tab['icon'] }}" />
                    </svg>{{ $tab['label'] }}</a>
            @endforeach
        </nav>
    @endif
@endsection
