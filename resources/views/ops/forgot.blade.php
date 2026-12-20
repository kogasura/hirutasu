{{--
    運営者のパスワードの再設定のメールを頼む（設計書 §11-5 の 4・§13-2）。見本は無いので、弁当屋の入口の部品で作る。
    送った後は、メールがあってもなくても同じ画面（ops.forgot-sent）を出す。
--}}
@extends('layouts.ops-entry')

@section('title', 'パスワードの再設定')
@section('heading', 'パスワードの再設定')
@section('back_url', route('public.ops.login'))
@section('back_label', 'ログイン')

@section('content')
    <x-action-form :action="route('public.ops.forgot.store')" submit="再設定のメールを送る" class="content">
        <x-field name="email" label="メール" type="email" inputmode="email" autocomplete="email" spellcheck="false" />
    </x-action-form>
@endsection
