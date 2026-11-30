{{--
    オーナーのホーム（設計書 §13-2・K-10・K-15・D-41）。下のナビの 1 番目。
    次のお弁当の日と月の個数は、お弁当の日と注文ができるまで「まだありません」の空の形。
    はじめの情報が済んでいなければ、/kitchen/setup への帯を出す。済んでいて、まだお店を始めていなければ（DRAFT）、/kitchen/start への帯を出す。
    店の状態は文脈の店から読む（KitchenContext）。
    知らせ（session の flash 'notice' の for が setup の物）は <x-action-form> の知らせと同じ形で出す。
--}}
@extends('layouts.kitchen')

@use('App\Domain\Kitchen\KitchenStatus')
@inject('kitchenContext', 'App\Support\Kitchen\KitchenContext')

@section('title', 'ホーム')
@section('heading', 'ホーム')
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
            <svg class="ico ok" aria-hidden="true"><use href="#i-check"/></svg>
            <span class="grow">{{ $noticeText }}</span>
        </div>
    @endif

    @if (! $setupDone)
        <div class="notice notice--quiet" data-setup-band>
            <span class="grow">はじめの情報がまだです</span>
            <a class="btn btn--text" href="{{ route('kitchen.setup') }}">入れる</a>
        </div>
    @elseif ($kitchenContext->kitchen()->status === KitchenStatus::Draft)
        <div class="notice notice--quiet" data-start-band>
            <span class="grow">お店をまだ始めていません</span>
            <a class="btn btn--text" href="{{ route('kitchen.start') }}">始める</a>
        </div>
    @endif

    <section aria-labelledby="home-next">
        <h2 class="section-label" id="home-next">次のお弁当の日</h2>
        <p class="lead">まだありません</p>
    </section>

    <section aria-labelledby="home-month">
        <h2 class="section-label" id="home-month">月の個数</h2>
        <p class="lead">まだありません</p>
    </section>
@endsection
