{{--
    お店を招待する（GET /ops/kitchens/invite・店の一覧の「お店を招待」から）。メール（必須）と店名（任意）。
    送ると店の一覧へ戻り、「招待中」の表に出る。断ったとき（登録済み・60 秒の内・入力の違い）は、この画面の欄の下に出す。
--}}
@extends('layouts.ops')

@section('title', 'お店を招待')
@section('heading', 'お店を招待')
@section('back_url', route('ops.kitchens.index'))
@section('back_label', '店の一覧')

@section('content')
    <x-action-form :action="route('ops.kitchen_accounts.invitations.store')" submit="招待を送る" class="content">
        <x-field name="invite_email" label="メール" type="email" required maxlength="254" inputmode="email" autocomplete="off" spellcheck="false" />
        <x-field name="invite_name" label="店名" optional maxlength="50" autocomplete="off" />
    </x-action-form>
@endsection
