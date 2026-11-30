{{--
    現場の詳細（設計書 §13-2・O-1・O-1b・O-5）。中身・直す・止める／再開（2 回押す）。
    「割り当てた店と QR」（O-2・O-4）は後の PR で足す。場所だけ空けておく。
--}}
@extends('layouts.ops')
@use('App\Domain\Geo\Prefecture')

@section('title', $site->name)
@section('heading', $site->name)
@section('back_url', route('ops.sites.index'))
@section('back_label', '現場')

@section('content')
    <section aria-labelledby="site-info">
        <h2 class="section-label" id="site-info">現場</h2>
        <ul class="list">
            <li>
                <span class="grow"><span class="meta">都道府県</span><span class="name">{{ Prefecture::name($site->prefecture) }}</span></span>
            </li>
            <li>
                <span class="grow"><span class="meta">住所</span><span class="name">{{ $site->address }}</span></span>
            </li>
            <li>
                <span class="grow"><span class="meta">配達の申し送り</span><span class="name">{{ $site->delivery_note ?? 'なし' }}</span></span>
            </li>
            <li>
                <span class="grow"><span class="meta">加算額</span><span class="name"><span class="num">{{ number_format($site->markup) }}</span> 円</span></span>
            </li>
            <li>
                @if ($site->stopped_at !== null)
                    <span class="state state--alert">止めています</span>
                @else
                    <span class="state state--done">動いています</span>
                @endif
            </li>
        </ul>
    </section>

    <x-button :href="route('ops.sites.edit', $site)" variant="outline">直す</x-button>

    @if ($site->stopped_at !== null)
        <x-confirm-twice :action="route('ops.sites.resume', $site)" label="現場を再開する" confirm="もう一度押すと再開します" notice="site" />
    @else
        <x-confirm-twice :action="route('ops.sites.stop', $site)" label="現場を止める" confirm="もう一度押すと止めます" variant="outline" notice="site" />
    @endif

    <section aria-labelledby="site-kitchens">
        <h2 class="section-label" id="site-kitchens">割り当てた店と QR</h2>
        <p class="lead">まだありません</p>
    </section>
@endsection
