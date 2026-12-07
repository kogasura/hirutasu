{{--
    弁当屋の「今日」（設計書 §13-2・K-15・D-52）。下のナビの 1 番目で、ログインの後に開く画面（route は kitchen.home・/kitchen）。
    今日（JST）がお弁当の日かと、今日の支払い済みの数を読むだけで出す（作る作業の画面への入口は M4）。
    次のお弁当の日は「明日」（/kitchen/tomorrow）に出す。掲載中でない店は、今日に払い済みの注文があれば日と数に $today['notice'] の字を添え、無ければ $unlisted の字だけを出す。月の個数は注文ができるまで「まだありません」の空の形。
    はじめの情報が済んでいなければ、/kitchen/setup への帯を出す。済んでいて、まだお店を始めていなければ（DRAFT）、/kitchen/start への帯を出す。
    知らせ（session の flash 'notice' の for が setup の物）は <x-action-form> の知らせと同じ形で出す。
    お店を始めた（押し直した）ときの知らせ（for が started）も、帯のあった所に出す（D-62）。
--}}
@extends('layouts.kitchen')

@section('title', '今日')
@section('heading', '今日')
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    @php
        $flash = session('notice');
        $noticeText = is_array($flash) && ($flash['for'] ?? null) === 'setup' && is_string($flash['text'] ?? null) ? $flash['text'] : null;
    @endphp
    @if ($noticeText !== null)
        <div class="notice" role="status" tabindex="-1" x-data="flashNotice">
            <svg class="ico ok" aria-hidden="true">
                <use href="#i-check" />
            </svg>
            <span class="grow">{{ $noticeText }}</span>
        </div>
    @endif
    @include('kitchen.partials.flash-notice', ['for' => 'started'])

    @if (!$setupDone)
        <div class="notice notice--quiet" data-setup-band>
            <span class="grow">はじめの情報がまだです</span>
            <a class="btn btn--text" href="{{ route('kitchen.setup') }}">入れる</a>
        </div>
    @elseif ($startable)
        <div class="notice notice--quiet" data-start-band>
            <span class="grow">お店をまだ始めていません</span>
            <a class="btn btn--text" href="{{ route('kitchen.start') }}">始める</a>
        </div>
    @endif

    @if ($unlisted !== null)
        <p class="lead" data-unlisted>{{ $unlisted }}</p>
    @else
        @if ($today['notice'] !== null)
            <div class="notice notice--quiet" data-paid-notice>
                <span class="grow">{{ $today['notice'] }}</span>
            </div>
        @endif
        <section aria-label="今日のお弁当" data-today>
            <div class="kakegami"><span class="day">{{ $today['label'] }}</span><span class="when" data-today-service>{{ $today['isServiceDay'] ? 'お弁当の日' : 'お休み' }}</span></div>
            <ul class="list">
                <li><span class="grow">支払い済み</span><span class="count" data-today-paid>{{ $today['paidTotal'] }}<span class="unit">食</span></span></li>
            </ul>
        </section>
    @endif

    <section aria-labelledby="home-month">
        <h2 class="section-label" id="home-month">月の個数</h2>
        <p class="lead">まだありません</p>
    </section>
@endsection
