{{--
    お店を始める（設計書 §6-2 K-2・Q-21・見本 g-shop.html の「お店の準備」）。DRAFT の店だけが開く。
    そろえるもの（KitchenReadiness の結果）を並べ、各画面へのリンクを置く。そろえば「お店を始める」を押せる。
    そろわないときは押せない形のボタンと、そばに押せない訳を出す（DADS）。
    知らせ（session の flash 'notice' の for が start の物）は <x-action-form> の知らせと同じ形で出す。
--}}
@extends('layouts.kitchen')

@section('title', 'お店を始める')
@section('heading', 'お店を始める')
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    @php
        $flash = session('notice');
        $noticeText = is_array($flash) && ($flash['for'] ?? null) === 'start' && is_string($flash['text'] ?? null) ? $flash['text'] : null;
    @endphp

    <div class="staterow"><span class="state state--open">準備中</span></div>

    <section aria-labelledby="start-items">
        <div class="staterow">
            <h2 class="section-label" id="start-items">そろえるもの</h2>
            <span><b class="num">{{ $doneCount }}</b> / <span class="num">{{ count($items) }}</span></span>
        </div>
        <div class="list">
            @foreach ($items as $item)
                <a href="{{ $item['url'] }}" data-readiness-item>
                    <span class="grow"><span class="name">{{ $item['label'] }}</span></span>
                    <span @class(['state', 'state--done' => $item['done'], 'state--open' => ! $item['done']])>{{ $item['done'] ? '済み' : 'まだ' }}</span>
                    <svg class="ico" aria-hidden="true"><use href="#i-chevron"/></svg>
                </a>
            @endforeach
        </div>
    </section>

    @if ($noticeText !== null)
        <div class="notice notice--alert" role="status" tabindex="-1" x-data="flashNotice">
            <span class="grow">{{ $noticeText }}</span>
        </div>
    @endif

    @if ($ready)
        <x-action-form :action="route('kitchen.start.store')" submit="お店を始める" />
    @else
        <div>
            <x-button aria-disabled="true" aria-describedby="start-why">お店を始める</x-button>
            <p class="btn-note" id="start-why">そろうと押せます</p>
        </div>
    @endif
@endsection
