{{--
  注文者の入口（G-01・/g/<QR のトークン>・設計書 §13-2・見本 ref/guest-mockup の m1・m8）。
  この PR は枠だけ: 試験中の帯・上の見出し（サービス名・現場名・店）・販売と調理の行・下に表記とプライバシー。
  お弁当の日・品目・申込みの内容は M3 の計画 PR-7b で足す。
  試験中の帯は launched が true でない間だけ。<meta> の noindex は layouts.app が同じ条件で付ける（§9-10）。
  トークンが URL に載るので、公開の後も MenuController が X-Robots-Tag: noindex を付ける。
--}}
@extends('layouts.app')

@section('title', $site->name)

@section('body')
    @unless ($launched)
        <p class="g-trial"><svg class="ico ico--sm" aria-hidden="true"><use href="#i-alert"/></svg>試験中（お金は動きません）</p>
    @endunless
    <header class="g-head">
        <p class="g-brand">昼タス</p>
        <h1>{{ $site->name }}</h1>
        <p class="g-maker">調理・お届け：{{ $kitchen->name }}</p>
    </header>
    <main class="content">
        <p class="g-seller">販売：{{ $seller->trade_name }}／調理・お届け：{{ $kitchen->name }}</p>
        <footer class="g-foot">
            <a href="{{ route('public.guest.legal') }}">特定商取引法に基づく表記</a>
            <a href="{{ route('public.guest.privacy') }}">プライバシー</a>
            <p>昼タス</p>
        </footer>
    </main>
@endsection
