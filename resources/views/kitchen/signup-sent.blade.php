{{--
  店の登録の「メールを送りました」（設計書 §11-4 の 2・見本 page-entry.html の「メールを送った」）。
  文はいつも同じ（メールの有無・送ったかどうかを出さない）。
--}}
@extends('layouts.guest')

@section('title', 'メールを送りました')
@section('heading', 'メールを送りました')
@section('back_url', route('public.kitchen.signup'))
@section('back_label', 'お店の登録')

@section('content')
    <div class="field">
        <span class="section-label"><span class="num">1 / 4</span> メール</span>
        <span class="meter" aria-hidden="true"><i class="is-on"></i><i></i><i></i><i></i></span>
    </div>
    <p class="lead">メールのリンクを開いてください</p>
    <div class="staterow">
        <span class="section-label">届かないとき</span>
        <x-tip label="届かないときのこと">迷惑メールのところも見てください</x-tip>
    </div>
    <x-button variant="text" :href="route('public.kitchen.signup')">メールを直す</x-button>
@endsection
