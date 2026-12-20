{{--
    運営者のパスワードを決め直す（設計書 §11-5 の 4・§11-4 の 7）。見本 g-entry.html の「パスワードを決める」の形。
    $state（App\Http\Controllers\Ops\LinkPage の STATE_*）で 3 つの形を出し分ける。
    - invalid: このリンクは使えない。再設定のメールを頼み直す。
    - form・button: ops/partials/link-form.blade.php
--}}
@extends('layouts.ops-entry')

@section('title', 'パスワードの再設定')
@section('heading', 'パスワードの再設定')

@section('content')
    @if ($state === \App\Http\Controllers\Ops\LinkPage::STATE_INVALID)
        <p class="lead">このリンクは使えません</p>
        <x-button variant="outline" :href="route('public.ops.forgot')">再設定のメールを送る</x-button>
    @else
        @include('ops.partials.link-form', [
            'checkAction' => route('public.ops.reset.check'),
            'storeAction' => route('public.ops.reset.store'),
            'checkLabel' => 'パスワードを決め直す',
            'passwordLabel' => '新しいパスワード（12 文字以上）',
        ])
    @endif
@endsection
