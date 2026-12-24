{{--
    QR の札（A5）（設計書 §6-1 O-2・O-4・D-86・§13-2・admin-design QR-4〜QR-8・見本 Card）。GET /ops/sites/{site}/qrs/{qr}/card（Cache-Control no-store）。
    URL は暗号化して持つトークンから、開くたびに作る（SiteQrIssuer::cardUrl）。止めた QR と、暗号化したトークンを持たない QR は 404（コントローラ）。
    札: サービス名のロゴ・現場名・店名・QR・URL。印刷はブラウザの印刷で、public/css/print.css が A5 の 1 枚にする。
    札の URL の字は https:// を外して短くする（手で打つ字を減らす）。QR の中身は https:// のついた URL のまま。
    QR は App\Support\Qr\QrSvg が作ったインラインの svg 要素（style 属性・script・外の参照を持たない・CSP に当たらない）。
    自分で作った SVG なので {!! !!} で生のまま出す（利用者の入力は入らない。URL はマスの形にだけなる）。
    下に「印刷する」（app.js の printCard・JS が動くときだけ出す）と「現場へ戻る」「チラシ発行」（A4 のチラシの画面へ）。これらは刷らない（print.css の .qr-card-tools）。
    print.css は、この画面でだけ本文の中の link で読む（HTML の link rel="stylesheet" は body の中に置ける）。サイドメニューと見出しの頭を刷らないのは ops.css。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\KitchenDirectory')
@use('App\Support\Assets')
@use('Illuminate\Support\Str')

@section('title', 'QR 発行')
@section('heading', 'QR 発行')

@section('content')
    <link rel="stylesheet" href="{{ Assets::url('css/print.css') }}">

    <div class="qr-card-page">
        <article class="qr-card" aria-labelledby="qr-card-site">
            <img class="qr-card__logo" src="{{ Assets::url('images/logo-compact.svg') }}" alt="ひるたす" width="140" height="40">
            <div>
                <h2 class="qr-card__site" id="qr-card-site">{{ $site->name }}</h2>
                <p class="qr-card__shop">{{ KitchenDirectory::displayName($kitchen) }}</p>
            </div>
            <div class="qr-card__qr" role="img" aria-label="注文の QR">{!! $qrSvg !!}</div>
            <p class="qr-card__url">{{ Str::chopStart($url, 'https://') }}</p>
        </article>

        <div class="qr-card-tools" x-data="printCard">
            <span hidden x-bind:hidden="printHidden"><x-button x-on:click="print">印刷する</x-button></span>
            <x-button :href="route('ops.sites.show', $site)" variant="text">現場へ戻る</x-button>
            <x-button :href="route('ops.sites.qrs.flyer', [$site, $qr])" variant="text">チラシ発行</x-button>
        </div>
    </div>
@endsection
