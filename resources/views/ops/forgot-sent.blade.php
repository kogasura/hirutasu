{{--
    再設定のメールを頼んだ後（設計書 §11-5 の 4）。見本 g-entry.html の「メールを送りました」の形。
    メールがあるか・パスワードを決めた人かで字を変えない（いつも同じ返事）。
--}}
@extends('layouts.ops-entry')

@section('title', 'メールを送りました')
@section('heading', 'メールを送りました')
@section('back_url', route('public.ops.forgot'))
@section('back_label', 'パスワードの再設定')

@section('content')
    <p class="lead">メールのリンクを開いてください</p>
    <div class="staterow">
        <p class="section-label">届かないとき</p>
        <x-tip label="届かないときのくわしいこと">迷惑メールのところも見てください</x-tip>
    </div>
    <x-button variant="text" :href="route('public.ops.forgot')">メールを直す</x-button>
@endsection
