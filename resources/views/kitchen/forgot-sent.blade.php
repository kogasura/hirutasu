{{-- 再設定のメールを頼んだ後（POST /kitchen/forgot の後の GET）。
     メールがあってもなくても、いつもこの画面（メールの有無を出さない）。 --}}
@extends('layouts.guest')

@section('title', 'メールを送りました')
@section('heading', 'メールを送りました')
@section('back_url', route('public.kitchen.login'))
@section('back_label', 'ログイン')

@section('content')
    <div class="staterow">
        <p class="lead">メールのリンクを開いてください</p>
        <x-tip label="届かないときのこと">迷惑メールのところも見てください</x-tip>
    </div>
    <x-button variant="text" :href="route('public.kitchen.forgot')">メールを直す</x-button>
@endsection
