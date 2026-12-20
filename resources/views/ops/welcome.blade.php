{{--
    招待を受けて、運営者がパスワードを決める（設計書 §11-5 の 3・§11-4 の 5）。見本 g-entry.html の「パスワードを決める」の形。
    $state（App\Http\Controllers\Ops\LinkPage の STATE_*）で 3 つの形を出し分ける。
    - invalid: このリンクは使えない（招待は運営者に送り直してもらう）。
    - form・button: ops/partials/link-form.blade.php
--}}
@extends('layouts.ops-entry')

@section('title', 'パスワードを決める')
@section('heading', 'パスワードを決める')

@section('content')
    @if ($state === \App\Http\Controllers\Ops\LinkPage::STATE_INVALID)
        <p class="lead">このリンクは使えません</p>
        <div class="staterow">
            <p class="section-label">招待を受け直すとき</p>
            <x-tip label="招待を受け直すときのくわしいこと">運営者に、招待を送り直してもらってください</x-tip>
        </div>
    @else
        @include('ops.partials.link-form', [
            'checkAction' => route('public.ops.welcome.check'),
            'storeAction' => route('public.ops.welcome.store'),
            'checkLabel' => '招待を受ける',
            'passwordLabel' => 'パスワード（12 文字以上）',
        ])
    @endif
@endsection
