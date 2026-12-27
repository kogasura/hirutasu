{{--
    パスワードを決める（設計書 §11-4 の 5・6・見本 hirutasu-vendor.html の entry-password）。
    $token: 確かめた token（まだ使っていない）。決める POST に hidden で渡す。
    $email: 登録のメール。パスワード管理の道具がパスワードと組にして覚えるための隠し欄に出す（送らない）。
    $needsConsent: 運営者の招待で、同意がまだのとき true。同意のチェックを出す（自分で登録した人は、登録のときに同意している）。
    エラーは x-field が $errors から出す（App\Http\Requests\Kitchen\WelcomeRequest）。
--}}
@use('App\Http\Requests\Kitchen\WelcomeRequest')
@extends('layouts.kitchen')

@section('title', 'パスワードを決める')
@section('heading', 'パスワードを決める')
@section('shopname', 'ひるたす')

@section('content')
    <div>
        <p class="section-label"><span class="num">2 / 4</span> パスワード</p>
        <span class="meter" aria-hidden="true"><i class="is-on"></i><i class="is-on"></i><i></i><i></i></span>
    </div>
    <x-action-form :action="route('public.kitchen.welcome.password')" submit="パスワードを確定する" class="content">
        <input type="hidden" name="token" value="{{ $token }}">
        <input class="sr" type="email" autocomplete="username" value="{{ $email }}" readonly tabindex="-1" aria-hidden="true">
        <x-field name="password" type="password" :label="'パスワード（' . WelcomeRequest::PASSWORD_MIN . ' 文字以上）'" required autocomplete="new-password" :minlength="WelcomeRequest::PASSWORD_MIN" />
        <x-field name="password_confirmation" type="password" label="もう一度" required autocomplete="new-password" :minlength="WelcomeRequest::PASSWORD_MIN" />
        @if ($needsConsent)
            @include('kitchen.partials.consent', ['checked' => request()->boolean('consent'), 'newTab' => true])
        @endif
    </x-action-form>
@endsection
