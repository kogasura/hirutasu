{{-- パスワードを決め直す画面（GET /kitchen/reset）。step で 2 つの形を出し分ける。
     confirm: メールのリンクを開いた先。token は使わず、ボタン（POST /kitchen/reset/check）で確かめる。
     password: 確かめた後。新しいパスワードを決める（POST /kitchen/reset）。 --}}
@extends('layouts.guest')

@section('title', 'パスワードの再設定')
@section('heading', 'パスワードの再設定')

@section('content')
    @if ($step === 'confirm')
        <x-action-form :action="route('public.kitchen.reset.check')" submit="パスワードを決める">
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="email" value="{{ $email }}">
        </x-action-form>
    @else
        <x-action-form :action="route('public.kitchen.reset.store')" submit="パスワードを確定する" class="content">
            {{-- パスワードの管理の道具に、どのメールのパスワードかを教える --}}
            <input class="sr" type="email" autocomplete="username" value="{{ $email }}" readonly tabindex="-1" aria-hidden="true">
            <x-field name="password" label="パスワード（12 文字以上）" type="password" autocomplete="new-password" minlength="12" maxlength="72" required />
        </x-action-form>
    @endif
@endsection
