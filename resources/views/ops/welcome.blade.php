{{--
    招待を受けて、運営者がパスワードを決める（設計書 §11-5 の 3・§11-4 の 5）。見本 g-entry.html の「パスワードを決める」の形。
    $state（App\Http\Requests\Ops\LinkCheckRequest の STATE_*）で 3 つの形を出し分ける。
    - button: リンクを開いただけ。ボタン（POST）で確かめる（開いただけでは token を使わない）。
    - form: 確かめた後。パスワードを入れる欄。
    - invalid: このリンクは使えない（招待は運営者に送り直してもらう）。
--}}
@extends('layouts.ops')

@section('title', 'パスワードを決める')
@section('heading', 'パスワードを決める')

@section('content')
    @if ($state === 'invalid')
        <p class="lead">このリンクは使えません</p>
        <div class="staterow">
            <p class="section-label">招待を受け直すとき</p>
            <x-tip label="招待を受け直すときのくわしいこと">運営者に、招待を送り直してもらってください</x-tip>
        </div>
    @elseif ($state === 'form')
        <x-action-form :action="route('public.ops.welcome.store')" submit="決める" class="content">
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="email" value="{{ $email }}">
            <x-field name="password" label="パスワード（8 文字以上）" type="password" autocomplete="new-password" minlength="8" maxlength="72" />
        </x-action-form>
    @else
        <x-action-form :action="route('public.ops.welcome.check')" submit="招待を受ける" class="content">
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="email" value="{{ $email }}">
        </x-action-form>
    @endif
@endsection
