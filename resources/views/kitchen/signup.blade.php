{{--
  店の登録（設計書 §11-4 の 1・§6-2 K-1・見本 page-entry.html の「お店の登録」）。受けるのはメールと同意のチェックだけ。
  送ると、形が正しければいつも「メールを送りました」へ移る（メールの有無を出さない）。
--}}
@extends('layouts.guest')

@section('title', 'お店の登録')
@section('heading', 'お店の登録')
@section('back_url', route('public.kitchen.login'))
@section('back_label', 'ログイン')

@php
    $bag = $errors ?? null;
    $consentError = $bag instanceof \Illuminate\Support\ViewErrorBag ? $bag->first('consent') : '';
@endphp

@section('content')
    <div class="field">
        <span class="section-label"><span class="num">1 / 4</span> メール</span>
        <span class="meter" aria-hidden="true"><i class="is-on"></i><i></i><i></i><i></i></span>
    </div>
    <x-action-form :action="route('public.kitchen.signup.store')" submit="登録のメールを送る" class="content">
        <x-field name="email" label="メール" type="email" required inputmode="email" autocomplete="email" spellcheck="false" />
        <div class="field">
            <label class="label" for="f-consent">
                <input id="f-consent" name="consent" type="checkbox" value="1" required @checked(old('consent'))
                    @if ($consentError !== '') aria-invalid="true" aria-describedby="f-consent-err" @endif>
                利用の取り決めとプライバシーに同意します
            </label>
            <x-button variant="text" :href="route('public.kitchen.terms')">利用の取り決めとプライバシー</x-button>
            @if ($consentError !== '')
                <p class="error" id="f-consent-err">＊{{ $consentError }}</p>
            @endif
        </div>
    </x-action-form>
@endsection
