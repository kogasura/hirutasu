{{-- 店のオーナーのログイン（GET /kitchen/login・見本 g-entry.html の「ログイン」）。
     上にロゴと見出し「お店のログイン」（運営者のログインと見分けるため・右上の添え字は出さない）。スマホの骨（layouts.app の .screen）のまま。
     運営者のログインへのリンクは置かない（運営の入口を店の人に見せない）。
     入れないときの文は 1 つだけ（メールがあるかを出さない）。パスワードを決め直した後は、上に知らせを出す。 --}}
@extends('layouts.app')

@section('title', 'お店のログイン')

@section('body')
    <header class="appbar k-login-head">
        <img src="{{ \App\Support\Assets::url('images/logo-compact.svg') }}" alt="昼タス" width="98" height="32">
        <h1>お店のログイン</h1>
    </header>
    <main class="content">
        @if (is_string(session('kitchen_login_notice')))
            <div class="notice" role="status" tabindex="-1" x-data="flashNotice">
                <svg class="ico ok" aria-hidden="true">
                    <use href="#i-check" />
                </svg>
                <span class="grow">{{ session('kitchen_login_notice') }}</span>
            </div>
        @endif

        <x-action-form :action="route('public.kitchen.login.store')" submit="ログイン" class="content">
            <x-field name="email" label="メール" type="email" inputmode="email" autocomplete="username" spellcheck="false" required />
            <x-field name="password" label="パスワード" type="password" autocomplete="current-password" required />
            <label class="toggle">
                <input type="checkbox" name="remember" value="1" @checked(old('remember') === '1')>
                <span class="track" aria-hidden="true"></span>
                <span>ログインしたまま</span>
            </label>
        </x-action-form>

        <x-button variant="text" :href="route('public.kitchen.forgot')">パスワードを忘れた</x-button>
    </main>
@endsection
