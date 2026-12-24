{{--
    チラシ（A4 の縦・表と裏の 2 ページ）（ユーザーの決定 2026-12-24）。GET /ops/sites/{site}/qrs/{qr}/flyer（Cache-Control no-store）。
    注文者向けの案内に、その現場・その店の QR を入れて出す。開ける条件は札（card）と同じ（止めた QR・暗号化したトークンを持たない QR は 404・コントローラ）。
    表: ロゴ・うたい文句・絵・3 つの良い所・「裏面へ」。裏: QR・ご注文の流れ（4 段の絵）・メニュー例・締めの文。
    メニュー例は、その店の弁当を並び順の上から 3 つ（FlyerMenu・値段は載せない）。写真が無ければ名前だけ。0 件なら段ごと出さない。
    印刷と PDF はブラウザの印刷でする（送信先を「PDF に保存」にすると PDF になる）。public/css/flyer.css が A4 の 2 枚にし、地の色も刷る。
    札の print.css（A5）は読まない。サイドメニューと見出しの頭を刷らないのは ops.css。
    QR は App\Support\Qr\QrSvg が作ったインラインの svg（利用者の入力は入らない）なので、{!! !!} で生のまま出す。
    流れの絵（images/flyer/step-*.png）と表の絵は、決まった画像（店ごとに変わらない）。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\KitchenDirectory')
@use('App\Support\Assets')

@section('title', 'チラシ発行')
@section('heading', 'チラシ発行')
@section('back_url', route('ops.sites.show', $site))
@section('back_label', '現場')

@php
    $shop = KitchenDirectory::displayName($kitchen);
    $points = [['phone', 'スマホで注文', '好きなお弁当を選ぶ'], ['truck', '仕事場に届く', '指定の場所で受け取る'], ['bowl', '地域のおいしさ', '地元のお店のお弁当']];
    $steps = ['QR を読む', '弁当を選ぶ', '注文・決済', '受け取る'];
@endphp

@section('content')
    <link rel="stylesheet" href="{{ Assets::url('css/flyer.css') }}">

    <div class="flyer-tools" x-data="printCard">
        <span hidden x-bind:hidden="printHidden"><x-button x-on:click="print">印刷・PDF 保存</x-button></span>
        <x-tip label="PDF にする方法">印刷の画面の送信先で「PDF に保存」を選ぶと、PDF になります。両面で刷るときは「長辺とじ」を選びます</x-tip>
        <x-button :href="route('ops.sites.qrs.card', [$site, $qr])" variant="text">QR 発行</x-button>
    </div>

    <div class="flyer">
        <article class="flyer-page flyer-front" aria-label="チラシの表">
            <img class="flyer-logo" src="{{ Assets::url('images/logo-compact.svg') }}" alt="ひるたす" width="224" height="64">
            <p class="flyer-tag">お昼をたすける。地域にプラス。</p>
            <h2 class="flyer-catch">山あいの仕事場にも、<br>おいしいお弁当を。</h2>
            <img class="flyer-hero" src="{{ Assets::url('images/flyer/hero.jpg') }}" alt="仕事場でお弁当を受け取る絵" width="492" height="492">
            <p class="flyer-lead">近くにコンビニや飲食店がなくても、<br>地域のお弁当を仕事場へお届けするサービスです。</p>
            <ul class="flyer-points">
                @foreach ($points as [$icon, $title, $text])
                    <li class="flyer-point">
                        <img src="{{ Assets::url('images/flyer/icon-' . $icon . '.svg') }}" alt="" width="64" height="64">
                        <p><b>{{ $title }}</b>{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
            <p class="flyer-turn">メニュー・ご注文方法は裏面へ →</p>
            <p class="flyer-foot">ひるたす</p>
        </article>

        <article class="flyer-page flyer-back" aria-label="チラシの裏">
            <header class="flyer-head">
                <h2 class="flyer-title">ご注文方法</h2>
                <img class="flyer-logo flyer-logo--sm" src="{{ Assets::url('images/logo-compact.svg') }}" alt="ひるたす" width="224" height="64">
            </header>

            <section class="flyer-scan">
                <div class="flyer-scan__qr" role="img" aria-label="注文の QR">{!! $qrSvg !!}</div>
                <div class="flyer-scan__body">
                    <h3 class="flyer-scan__title">スマホで QR を読み取って注文</h3>
                    <p class="flyer-scan__text">注文締切・受取場所は、注文画面や<br>現場の案内で確認してください。</p>
                    <p class="flyer-scan__site">{{ $site->name }}・{{ $shop }}</p>
                </div>
            </section>

            <section class="flyer-flow">
                <h3 class="flyer-h">ご注文の流れ</h3>
                <ol class="flyer-steps">
                    @foreach ($steps as $i => $step)
                        <li class="flyer-step">
                            <span class="flyer-step__num">{{ $i + 1 }}</span>
                            <b class="flyer-step__title">{{ $step }}</b>
                            <img class="flyer-step__img" src="{{ Assets::url('images/flyer/step-' . ($i + 1) . '.png') }}" alt="" width="1160" height="440">
                        </li>
                    @endforeach
                </ol>
            </section>

            @if ($menus !== [])
                <section class="flyer-menu">
                    <h3 class="flyer-h">メニュー例</h3>
                    <ul class="flyer-menu__list">
                        @foreach ($menus as $menu)
                            <li class="flyer-menu__item">
                                @if ($menu['photoUrl'] !== null)
                                    <img class="flyer-menu__photo" src="{{ $menu['photoUrl'] }}" alt="">
                                @endif
                                <b class="flyer-menu__name">{{ $menu['name'] }}</b>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <p class="flyer-close">ご利用前に、現場のご案内をご確認ください。</p>
            <p class="flyer-foot">ひるたす</p>
        </article>
    </div>
@endsection
