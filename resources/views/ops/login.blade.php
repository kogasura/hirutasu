{{--
    運営者のログイン（設計書 §11-5・§13-2）。骨は layouts.ops-entry（白い地・中央の 1 列・ロゴ）。
    「ログインしたまま」のチェックは出さない（運営者は使わない）。
    パスワードを決めた後の知らせ（flash の notice・for は login）は、form の下に出る。
    いちばん下に、お店のログインへのリンク（お店の画面からここへのリンクは置かない）。
--}}
@extends('layouts.ops-entry')

@section('title', '運営者ログイン')
@section('heading', '運営者ログイン')

@section('content')
    <x-action-form :action="route('public.ops.login.store')" submit="ログイン" notice="login" class="content">
        <x-field name="email" label="メール" type="email" inputmode="email" autocomplete="username" spellcheck="false" />
        <x-field name="password" label="パスワード" type="password" autocomplete="current-password" />
    </x-action-form>
    <x-button variant="text" :href="route('public.ops.forgot')">パスワードを忘れた</x-button>
    <div class="ops-entry__foot">
        <x-button variant="text" :href="route('public.kitchen.login')">お店の方のログインはこちら</x-button>
    </div>
@endsection
