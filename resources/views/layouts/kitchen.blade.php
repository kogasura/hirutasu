{{--
    弁当屋（kitchen）の画面の骨。見本 g-*.html の appbar の形。骨は layouts.guest と同じなので、それを使う。
    @section('title')・@section('heading') の見出し・@section('shopname') の店の名前・@section('content') の中身。
    下のナビより奥の画面は @section('crumbs') に <x-crumbs> を入れる（今いる場所までの道。上の階層を押すと戻る・D-117）。
    ログインの前の画面（登録・パスワードの再設定）は @section('back_url') と @section('back_label')（「（back_label）へ戻る」）のまま。

    下のナビ（4 列の tabbar・D-52）は、オーナーの組の route（kitchen.*）でだけ出す。今日・明日・メニュー・お店の順で、1 番目の今日がログインの後に開く画面。
    はじめの情報（kitchen.setup*）は登録の流れの途中なので出さない（見本 g-entry.html の entry-profile に合わせる）。
    ほかの行き先は route があるときだけ出す（無い route へのリンクを置かない）。

    操作の後の知らせ（session の flash 'notice'）は、ここの <x-toast> が全部の画面で出す（D-77）。画面ごとに知らせを置かない。
--}}
@extends('layouts.guest')

@section('body')
    @parent
    <x-toast />
    @if (request()->routeIs('kitchen.*') && !request()->routeIs('kitchen.setup', 'kitchen.setup.*'))
        {{-- 長い行を折らない設定で 1 行に詰まるので外す --}}
        {{-- blade-formatter-disable --}}
        @php
            $tabs = array_filter([
                ['route' => 'kitchen.home', 'label' => '今日', 'icon' => 'i-today'],
                ['route' => 'kitchen.tomorrow', 'label' => '明日', 'icon' => 'i-clock'],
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
