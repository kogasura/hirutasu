{{--
    はじめの情報（設計書 §13-2・§11-4 の 6・K-4・見本 g-entry.html の「はじめの情報」）。
    店の名前・発注の知らせの宛先・オーナーの氏名と電話。保存したらホームへ戻る（PRG）。
--}}
@extends('layouts.kitchen')

@section('title', 'はじめの情報')
@section('heading', 'はじめの情報')
@section('shopname', 'ひるたす')

@section('content')
    <x-action-form :action="route('kitchen.setup.store')" submit="次へ" class="content">
        <x-field name="name" label="店の名前" :value="$name" required autocomplete="organization" maxlength="50" />
        <x-field name="notify_email" label="発注の知らせの宛先" type="email" :value="$notifyEmail" required inputmode="email" autocomplete="email" spellcheck="false" maxlength="254" />
        <x-field name="owner_name" label="お名前" :value="$ownerName" required autocomplete="name" maxlength="50" />
        <x-field name="owner_phone" label="電話" type="tel" :value="$ownerPhone" required inputmode="tel" autocomplete="tel" />
    </x-action-form>
@endsection
