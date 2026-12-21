{{--
    QR の札（A5）（設計書 §6-1 O-2・O-4・§13-2）。QR を出した POST の返事でだけ描く（PRG にしない・Cache-Control no-store）。
    URL（トークン）はこの画面でだけ出る。読み直しても、もう一度は出ない（同じ組の 2 枚目は断る）。
    札: サービス名・現場名・店名・QR・URL。印刷はブラウザの印刷で、public/css/print.css が A5 の 1 枚にする。
    札の URL の字は https:// を外して短くする（手で打つ字を減らす）。QR の中身は https:// のついた URL のまま。
    QR は App\Support\Qr\QrSvg が作ったインラインの svg 要素（style 属性・script・外の参照を持たない・CSP に当たらない）。
    自分で作った SVG なので {!! !!} で生のまま出す（利用者の入力は入らない。URL はマスの形にだけなる）。
    print.css は、この画面でだけ本文の中の link で読む（HTML の link rel="stylesheet" は body の中に置ける）。サイドメニューと見出しの頭を刷らないのは ops.css。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\KitchenDirectory')
@use('App\Support\Assets')
@use('Illuminate\Support\Str')

@section('title', 'QR の札')
@section('heading', 'QR の札')
@section('back_url', route('ops.sites.show', $site))
@section('back_label', $site->name)

@section('content')
    <link rel="stylesheet" href="{{ Assets::url('css/print.css') }}">

    <article class="qr-card" aria-labelledby="qr-card-site">
        <p class="qr-card__service">昼タス</p>
        <h2 class="qr-card__site" id="qr-card-site">{{ $site->name }}</h2>
        <p class="qr-card__shop">{{ KitchenDirectory::displayName($kitchen) }}</p>
        <div class="qr-card__qr" role="img" aria-label="注文の QR">{!! $qrSvg !!}</div>
        <p class="qr-card__url">{{ Str::chopStart($url, 'https://') }}</p>
    </article>

    <div class="qr-card-tools">
        <x-tip label="札のこと">ブラウザの印刷で A5 の札を刷ります。この URL はこの画面でだけ出ます。</x-tip>
        <x-button :href="route('ops.sites.show', $site)" variant="outline">現場へ戻る</x-button>
    </div>
@endsection
