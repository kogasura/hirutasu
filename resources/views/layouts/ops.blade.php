{{--
    運営者（ops）の画面の骨。見本は無いので、弁当屋の見本の appbar の形に合わせる。
    @section('title')・@section('heading') の見出し・右の添え字は「運営」で決まり・@section('content') の中身。
    戻るのある画面は @section('back_url') と @section('back_label') を足す（戻るの下に見出し）。
--}}
@extends('layouts.app')

@section('body')
    @hasSection('back_url')
        <header class="appbar appbar--sub">
            <a class="back" href="@yield('back_url')"><svg class="ico" aria-hidden="true"><use href="#i-back"/></svg>@yield('back_label', '戻る')</a>
            <span class="shopname">運営</span>
            <h1>@yield('heading')</h1>
        </header>
    @else
        <header class="appbar">
            <h1>@yield('heading')</h1>
            <span class="shopname">運営</span>
        </header>
    @endif
    <main class="content">
        @yield('content')
    </main>
@endsection
