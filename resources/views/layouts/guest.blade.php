{{--
    現場の注文者（ログインなし）と、エラーの画面の骨。弁当屋の見本の appbar の形に合わせる。
    @section('title')・@section('heading') の見出し・@section('shopname') の添え字（現場名など・無くてよい。弁当屋のログイン中は押すとログアウトが開く・layouts.partials.shopname）・@section('content') の中身。
    戻るのある画面は @section('back_url') と @section('back_label') を足す（「（back_label）へ戻る」の下に見出し）。
    弁当屋のログイン後の、下のナビより奥の画面は、戻るの代わりに @section('crumbs') に <x-crumbs> を入れる（1 段目に今いる場所までの道、2 段目に見出しと添え字・D-117）。
--}}
@extends('layouts.app')

@section('body')
    @hasSection('crumbs')
        <header class="appbar appbar--crumbs">
            @yield('crumbs')
            <h1>@yield('heading')</h1>
            @include('layouts.partials.shopname')
        </header>
    @elseif (\Illuminate\Support\Facades\View::hasSection('back_url'))
        <header class="appbar appbar--sub">
            <a class="back" href="@yield('back_url')"><svg class="ico" aria-hidden="true">
                    <use href="#i-back" />
                </svg>
                @hasSection('back_label')
                    @yield('back_label')へ戻る
                @else
                    戻る
                @endif
            </a>
            @include('layouts.partials.shopname')
            <h1>@yield('heading')</h1>
        </header>
    @else
        <header class="appbar">
            <h1>@yield('heading')</h1>
            @include('layouts.partials.shopname')
        </header>
    @endif
    <main class="content">
        @yield('content')
    </main>
@endsection
