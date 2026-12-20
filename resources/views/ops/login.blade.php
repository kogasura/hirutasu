{{--
    運営者のログイン（設計書 §11-5・§13-2）。見本は無いので、弁当屋の入口（見本 g-entry.html のログイン）の部品で作る。
    「ログインしたまま」のチェックは出さない（運営者は使わない）。
    パスワードを決めた後の知らせ（flash の notice・for は login）は、form の下に出る。
--}}
@extends('layouts.ops-entry')

@section('title', 'ログイン')
@section('heading', 'ログイン')

@section('content')
    <x-action-form :action="route('public.ops.login.store')" submit="ログイン" notice="login" class="content">
        <x-field name="email" label="メール" type="email" inputmode="email" autocomplete="username" spellcheck="false" />
        <x-field name="password" label="パスワード" type="password" autocomplete="current-password" />
    </x-action-form>
    <x-button variant="text" :href="route('public.ops.forgot')">パスワードを忘れた</x-button>
@endsection
