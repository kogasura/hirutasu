{{--
    運営者のログインの前の画面（ログイン・パスワードの再設定・招待の受け取り）の骨。サイドメニューは出さない（admin-design L-8）。
    ログインした後の骨（layouts.ops）と同じ色あい（白い地・黒の下線の字のリンク・public/css/ops.css）にして、お店の画面（ベージュの地）と見分けられるようにする。
    画面の中央に幅 400px の 1 列。上にロゴ、その下に見出し（h1）と中身。
    @section('title')・@section('heading') の見出し・@section('content') の中身。
    戻るのある画面は @section('back_url') と @section('back_label') を足す（見出しの上に「（back_label）へ戻る」）。
--}}
@extends('layouts.app')

@use('App\Support\Assets')

@section('frame', 'ops-entry')

@section('styles')
    <link rel="stylesheet" href="{{ Assets::url('css/ops.css') }}">
@endsection

@section('body')
    <main class="ops-main">
        <img class="ops-entry__logo" src="{{ Assets::url('images/logo-compact.svg') }}" alt="ひるたす" width="112" height="32">
        <header class="ops-head">
            @hasSection('back_url')
                <a class="ops-back" href="@yield('back_url')">@yield('back_label')へ戻る</a>
            @endif
            <h1>@yield('heading')</h1>
        </header>
        @yield('content')
    </main>
@endsection
