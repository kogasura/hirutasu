{{--
    弁当屋の「明日」（設計書 §13-2・K-10・D-52・見本 g-today.html の「明日の数」）。下のナビの 2 番目。
    次のお弁当の日（今日より後の最初のお弁当の日。締切の後も出す）と、その日の受付終了・締切・支払い済みの数（合計と品目ごと）を読むだけで出す。
    締切の前は「受付中」と「いまの数」、締切の後は「確定」と「合計」（見本の 2 つの形）。
    掲載中でない店は、払い済みの注文がある最初の日を $day['notice'] の字を添えて出し、無ければ $unlisted の字だけを出す。
    お弁当の日が無ければ「次のお弁当の日はまだありません」。「この数で作ります」などの操作は M4 で足す。
--}}
@extends('layouts.kitchen')

@section('title', '明日')
@section('heading', '明日')
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    @if ($unlisted !== null)
        <p class="lead" data-unlisted>{{ $unlisted }}</p>
    @elseif ($day === null)
        <p class="lead" data-next-none>次のお弁当の日はまだありません</p>
    @else
        @if ($day['notice'] !== null)
            <div class="notice notice--quiet" data-paid-notice>
                <span class="grow">{{ $day['notice'] }}</span>
            </div>
        @endif
        <section aria-label="次のお弁当の日" data-next>
            <div class="kakegami"><span class="day">{{ $day['label'] }}</span>
                @if ($day['when'] !== null)
                    <span class="when">{{ $day['when'] }}</span>
                @endif
            </div>
            <div class="staterow">
                <span @class([
                    'state',
                    'state--fixed' => $day['confirmed'],
                    'state--open' => !$day['confirmed'],
                ]) data-next-state>{{ $day['confirmed'] ? '確定' : '受付中' }}</span>
            </div>
            <ul class="list">
                <li><span class="grow">受付終了</span><span class="num" data-next-ordering-ends>{{ $day['orderingEnds'] }}</span></li>
                <li><span class="grow">締切</span><span class="num" data-next-cutoff>{{ $day['cutoff'] }}</span></li>
            </ul>
        </section>

        <section aria-labelledby="next-paid">
            <h2 class="section-label" id="next-paid">{{ $day['confirmed'] ? '合計' : 'いまの数' }}</h2>
            <div class="hero-num" data-next-total><b>{{ $day['total'] }}</b><span>食</span></div>
            @if ($day['lines'] !== [])
                <ul class="list" data-next-lines>
                    @foreach ($day['lines'] as $line)
                        <li><span class="grow"><span class="name">{{ $line['name'] }}</span></span><span class="count">{{ $line['quantity'] }}<span class="unit">食</span></span></li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
@endsection
