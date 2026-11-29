{{-- パスワードの再設定のメールを頼む画面（GET /kitchen/forgot）。
     リンクを使えなかったときは、上に断りを出す（どこが違うかは出さない）。 --}}
@extends('layouts.guest')

@section('title', 'パスワードの再設定')
@section('heading', 'パスワードの再設定')
@section('back_url', route('public.kitchen.login'))
@section('back_label', 'ログイン')

@section('content')
    @if (is_string(session('kitchen_reset_refused')))
        <div class="notice notice--alert" role="status" tabindex="-1" x-data="flashNotice">
            <span class="grow">{{ session('kitchen_reset_refused') }}</span>
        </div>
    @endif

    <x-action-form :action="route('public.kitchen.forgot.store')" submit="再設定のメールを送る" class="content">
        <x-field name="email" label="メール" type="email" inputmode="email" autocomplete="email" spellcheck="false" required />
    </x-action-form>
@endsection
