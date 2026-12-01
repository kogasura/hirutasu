{{-- 店のオーナーのログイン（GET /kitchen/login・見本 g-entry.html の「ログイン」）。
     入れないときの文は 1 つだけ（メールがあるかを出さない）。パスワードを決め直した後は、上に知らせを出す。 --}}
@extends('layouts.guest')

@section('title', 'ログイン')
@section('heading', '昼タス')
@section('shopname', 'お店の方')

@section('content')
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
@endsection
