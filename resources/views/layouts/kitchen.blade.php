{{--
    弁当屋（kitchen）の画面の骨。見本 g-*.html の appbar の形。
    @section('title')・@section('heading') の見出し・@section('shopname') の店の名前・@section('content') の中身。
    戻るのある画面は @section('back_url') と @section('back_label') を足す（戻るの下に見出し）。
--}}
@extends('layouts.app')

@section('body')
    @hasSection('back_url')
        <header class="appbar appbar--sub">
            <a class="back" href="@yield('back_url')"><svg class="ico" aria-hidden="true"><use href="#i-back"/></svg>@yield('back_label', '戻る')</a>
            @hasSection('shopname')
                <span class="shopname">@yield('shopname')</span>
            @endif
            <h1>@yield('heading')</h1>
        </header>
    @else
        <header class="appbar">
            <h1>@yield('heading')</h1>
            @hasSection('shopname')
                <span class="shopname">@yield('shopname')</span>
            @endif
        </header>
    @endif
    <main class="content">
        @yield('content')
    </main>
@endsection
