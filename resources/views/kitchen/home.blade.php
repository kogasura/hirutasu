{{--
    弁当屋の「今日」（設計書 §13-2・D-52）。下のナビの 1 番目で、ログインの後に開く画面（route は kitchen.home・/kitchen）。
    今日（JST）がお弁当の日かと、今日の締切・支払い済みの数（合計と品目ごと）を出す。進み具合（K-11）の操作は partials/day-progress と day-sites。部品と言葉は「明日」と同じ（k-block・k-day・k-panel）。
    「今日のお弁当」の面は、上の段に日付と状態（締切の前は「受付中」、後は「確定」、お休みの日は「お休み」）。締切 ⓘ と時刻は締切の前だけ出す。
    数は締切の前は「今日の注文予定の数」、後は「今日の注文の数（確定）」。品目ごとは注文のある品目だけ（$items）で、上限と残りは締切の前だけ。お休みの日は数と品目ごとを出さない。
    いちばん下に配達先ごとの内訳（kitchen.partials.day-sites）。注文があるときだけ。
    次のお弁当の日は「明日」（/kitchen/tomorrow）に出す。掲載中でない店は、今日に払い済みの注文があれば日と数に $today['notice'] の字を添え、無ければ $unlisted の字だけを出す（始める前の店は帯だけで、字は出さない）。
    はじめの情報が済んでいなければ、/kitchen/setup への帯を出す。済んでいて、まだお店を始めていなければ（DRAFT）、/kitchen/start への帯を出す。
    知らせ（session の flash 'notice' の for が setup の物と、お店を始めた・押し直したときの started の物・D-62）は、
    kitchen.partials.flash-notice で <x-action-form> の知らせと同じ形で出す。
--}}
@extends('layouts.kitchen')

@section('title', '今日')
@section('heading', '今日')
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    @include('kitchen.partials.flash-notice', ['for' => 'setup'])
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
    @elseif ($today !== null)
        @if ($today['notice'] !== null)
            <div class="notice notice--quiet" data-paid-notice>
                <span class="grow">{{ $today['notice'] }}</span>
            </div>
        @endif
        <section class="k-block k-day" aria-labelledby="today-day" data-today>
            <div class="k-day__top">
                <div>
                    <h2 class="k-day__when" id="today-day">今日のお弁当</h2>
                    <p class="k-day__date">{{ $today['label'] }}</p>
                </div>
                <span @class([
                    'state',
                    'state--fixed' => $today['isServiceDay'] && $today['confirmed'],
                    'state--open' => $today['isServiceDay'] && !$today['confirmed'],
                ]) data-today-service>{{ !$today['isServiceDay'] ? 'お休み' : ($today['confirmed'] ? '確定' : '受付中') }}</span>
            </div>
            @if ($today['isServiceDay'] && !$today['confirmed'])
                <div class="k-day__cutoff">
                    <span class="k-day__label">締切<x-tip class="tip--start" label="締切のこと">新しい注文は締切の {{ \App\Domain\ServiceDay\CutoffPolicy::ORDERING_ENDS_MINUTES_BEFORE_CUTOFF }} 分前まで。締切の後は数が変わりません</x-tip></span>
                    <span class="num k-day__time" data-today-cutoff>{{ $today['cutoff'] }}</span>
                </div>
            @endif
        </section>

        {{-- お休みの日は出さない。ただし払い済みの注文があれば出す（休みの後に支払いが届いた時など） --}}
        @if ($today['isServiceDay'] || $today['total'] > 0)
            <section class="k-block" aria-labelledby="today-paid-label">
                <div class="k-block__head">
                    <h2 class="section-label k-block__title" id="today-paid-label">{{ $today['confirmed'] ? '今日の注文の数（確定）' : '今日の注文予定の数' }}</h2>
                    <x-tip label="数のこと">{{ $today['confirmed'] ? '締切を過ぎたので、この数から変わりません' : '支払い済みの注文の数です。締切までは変わることがあります' }}</x-tip>
                </div>
                <div class="k-panel">
                    <div class="hero-num" data-today-paid><b>{{ $today['total'] }}</b><span>食</span></div>
                </div>
            </section>

            @include('kitchen.partials.day-progress', ['date' => $today['date'], 'isToday' => true])

            @if ($items !== [])
                <section class="k-block" aria-labelledby="today-items-label" data-today-items>
                    <div class="k-items__head">
                        <h2 class="section-label k-block__title" id="today-items-label">品目ごと</h2>
                    </div>
                    <ul class="list">
                        <li class="k-items__cols" data-today-cols>
                            <span class="grow">品目</span>
                            <span>{{ $today['confirmed'] ? '注文' : '注文予定' }}</span>
                        </li>
                        @foreach ($items as $item)
                            <li data-item-row>
                                <span class="grow">
                                    <span class="name">{{ $item['name'] }}</span>
                                    @if (!$today['confirmed'] && $item['limit'] !== null)
                                        {{-- 「・」の前後に空きを入れないよう 1 行に置く --}}
                                        {{-- blade-formatter-disable --}}
                                        <span class="meta" data-item-limit>上限 {{ $item['limit'] }} 食・<b>{{ $item['remaining'] === 0 ? '売り切れ' : '残り ' . $item['remaining'] . ' 食' }}</b></span>
                                        {{-- blade-formatter-enable --}}
                                    @endif
                                </span>
                                <span class="count">{{ $item['count'] }}<span class="unit">食</span></span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @include('kitchen.partials.day-sites', ['date' => $today['date'], 'isToday' => true])
        @endif
    @endif
@endsection
