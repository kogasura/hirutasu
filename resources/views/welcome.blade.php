{{--
  トップの画面（GET /）＝サービスの紹介（ランディングページ・D-102）。
  読む人は 3 者（注文する作業員・現場の会社・お店）。紹介だけで、問い合わせの窓口は置かない。
  お店の方の入口はログインだけ（登録は置かない・ユーザーの決定 2026-12-22）。運営者の入口（/ops/login）も置かない。
  この画面だけの例外: 説明文を書く・PC の幅でも読める形にする（CSS は css/landing.css・この画面でだけ読む）。
  検索に載せない印は SearchIndexing が決める（公開の後は、この画面には付けない）。
  名前は $brand の 1 か所で替える（ロゴの絵と <title> は別）。一番上の絵は案内の資料の表紙の絵、画面の絵は手元の見本の店の物（images/landing/）。
  リンクは route 名で書く（URL が替わっても直さずに済む）。
--}}
@extends('layouts.app')

@php
    $brand = '昼タス';
    $steps = [['現場の QR を読む', 'スマホのカメラで読むと、注文のページが開きます。アプリは要りません。', '注文のページの最初の画面。現場の名前と、お弁当の日が出ている'], ['お弁当を選ぶ', '食べたいお弁当と数を選びます。', 'お弁当の一覧で、カツ丼を 1 食選んだ画面'], ['決済する', '内容と合計を確かめて、前払いで決済します。', '申込みの内容と合計、決済へのボタンの画面'], ['受取番号で受け取る', '画面の受取番号を見せて、現場で受け取ります。', '支払い済みの印と、受取番号が大きく出ている画面']];
@endphp

@section('frame', 'lp')

@section('styles')
    <link rel="stylesheet" href="{{ \App\Support\Assets::url('css/landing.css') }}">
@endsection

@section('body')
    {{-- 公開の前は、注文の画面と同じ「試験中」の帯を出す（D-32・§9-10） --}}
    @unless (config('hirutasu.launched') === true)
        <p class="g-trial lp-trial"><svg class="ico ico--sm" aria-hidden="true">
                <use href="#i-alert" />
            </svg>試験中（お金は動きません）</p>
    @endunless
    <header class="lp-head">
        <img src="{{ \App\Support\Assets::url('images/logo-compact.svg') }}" alt="{{ $brand }}" width="98" height="32">
        <a class="lp-head__login" href="{{ route('public.kitchen.login') }}">お店の方のログイン</a>
    </header>
    <main>
        <section class="lp-hero">
            <div class="lp-hero__text">
                <h1><span>現場のお昼を、</span><span>スマホで注文。</span></h1>
                <p class="lp-hero__lead">{{ $brand }}は、近くにお店が少ない現場へ、地域のお弁当屋さんのお弁当を届けるサービスです。</p>
                <p class="lp-hero__note">現場の QR からご注文ください。</p>
            </div>
            <img class="lp-hero__art" src="{{ \App\Support\Assets::url('images/landing/hero.webp') }}" alt="山あいの現場で、作業員がお弁当を受け取っている絵" width="492" height="492">
        </section>

        <section class="lp-sec" aria-labelledby="lp-points">
            <h2 id="lp-points">{{ $brand }}でできること</h2>
            <ul class="lp-cards">
                <li class="lp-card">
                    <svg class="ico lp-card__ico" aria-hidden="true">
                        <use href="#i-qr" />
                    </svg>
                    <h3>スマホで注文</h3>
                    <p>現場に貼った QR を読むだけ。会員の登録は要りません。</p>
                </li>
                <li class="lp-card">
                    <svg class="ico lp-card__ico" aria-hidden="true">
                        <use href="#i-truck" />
                    </svg>
                    <h3>現場に届く</h3>
                    <p>お弁当は、お店が現場まで届けます。</p>
                </li>
                <li class="lp-card">
                    <svg class="ico lp-card__ico" aria-hidden="true">
                        <use href="#i-store" />
                    </svg>
                    <h3>地域のお店のお弁当</h3>
                    <p>作るのは、地元のお弁当屋さんです。</p>
                </li>
            </ul>
        </section>

        <section class="lp-sec" aria-labelledby="lp-flow">
            <h2 id="lp-flow">ご注文の流れ</h2>
            <ol class="lp-steps">
                @foreach ($steps as [$title, $text, $alt])
                    <li class="lp-step">
                        <img class="lp-phone" src="{{ \App\Support\Assets::url('images/landing/step-' . $loop->iteration . '.webp') }}" alt="{{ $alt }}" width="320" height="452" loading="lazy">
                        <h3><span class="lp-step__no num">{{ $loop->iteration }}</span>{{ $title }}</h3>
                        <p>{{ $text }}</p>
                    </li>
                @endforeach
            </ol>
            <p class="lp-small">画面は見本です。お弁当の種類・値段・締切は、現場ごとの注文のページでご確認ください。</p>
        </section>

        <section class="lp-sec" aria-labelledby="lp-for">
            <h2 id="lp-for">それぞれの方へ</h2>
            <ul class="lp-cards">
                <li class="lp-card">
                    <h3>注文する方</h3>
                    <p>支払いは注文のときに済みます。現場でお金のやり取りはありません。取消の期限までは、取り消すと全額が戻ります。</p>
                </li>
                <li class="lp-card">
                    <h3>現場の会社の方</h3>
                    <p>現場での準備は、QR を貼るだけです。注文の取りまとめも、集金も要りません。</p>
                </li>
                <li class="lp-card">
                    <h3>お店の方</h3>
                    <p>注文は締切でまとまり、現場ごとの数をメールでお知らせします。代金は、注文する方が前払いします。集金は要りません。</p>
                    <x-button variant="outline" :href="route('public.kitchen.login')">ログイン</x-button>
                </li>
            </ul>
        </section>
    </main>
    <footer class="lp-foot">
        <a href="{{ route('public.guest.legal') }}">特定商取引法に基づく表記</a>
        <a href="{{ route('public.guest.privacy') }}">プライバシー</a>
        <p>{{ $brand }}</p>
    </footer>
@endsection
