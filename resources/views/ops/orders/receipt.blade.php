{{--
    注文の領収書（GET /ops/orders/{order}/receipt・設計書 §6-1 O-22・§13-2・M3 の計画 PR-13）。
    中身は注文者の完了画面の領収書（G-4 の (2)）と同じ部品（g/partials/receipt）を置く。値は OrderReceiptView が組む。
    試験の注文（$test・livemode=false）は、領収書の上に「試験の注文です（お金は動いていません）」の印を出す（計画 A-7）。
    印は印刷でも刷る（本物の領収書と取り違えないため）。
    印刷は完了画面と同じく、public/css/print.css を本文の中の link で読む（A5 の縦・appbar は刷らない）。
    注文の一覧（O-9）は M4 なので、戻る先はホーム。
--}}
@extends('layouts.ops')

@use('App\Support\Assets')

@section('title', '領収書')
@section('heading', '注文の領収書')
@section('back_url', route('ops.home'))
@section('back_label', 'ホーム')

@section('content')
    <link rel="stylesheet" href="{{ Assets::url('css/print.css') }}">
    @if ($test)
        <div class="notice notice--alert" role="note"><svg class="ico" aria-hidden="true"><use href="#i-alert"/></svg><strong class="grow">試験の注文です（お金は動いていません）</strong></div>
    @endif
    @include('g.partials.receipt', ['receipt' => $receipt])
@endsection
