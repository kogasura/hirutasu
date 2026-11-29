{{--
    運営者のパスワードを決め直す（設計書 §11-5 の 4・§11-4 の 7）。見本 g-entry.html の「パスワードを決める」の形。
    $state（App\Http\Requests\Ops\LinkCheckRequest の STATE_*）で 3 つの形を出し分ける。
    - button: リンクを開いただけ。ボタン（POST）で確かめる（開いただけでは token を使わない）。
    - form: 確かめた後。パスワードを入れる欄。
    - invalid: このリンクは使えない。再設定のメールを頼み直す。
--}}
@extends('layouts.ops')

@section('title', 'パスワードの再設定')
@section('heading', 'パスワードの再設定')

@section('content')
    @if ($state === 'invalid')
        <p class="lead">このリンクは使えません</p>
        <x-button variant="outline" :href="route('public.ops.forgot')">再設定のメールを送る</x-button>
    @elseif ($state === 'form')
        <x-action-form :action="route('public.ops.reset.store')" submit="決める" class="content">
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="email" value="{{ $email }}">
            <x-field name="password" label="新しいパスワード（8 文字以上）" type="password" autocomplete="new-password" minlength="8" maxlength="72" />
        </x-action-form>
    @else
        <x-action-form :action="route('public.ops.reset.check')" submit="パスワードを決め直す" class="content">
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="email" value="{{ $email }}">
        </x-action-form>
    @endif
@endsection
