{{--
    弁当屋の「明日」（設計書 §13-2・K-10・D-52・見本 g-today.html の「明日の数」）。下のナビの 2 番目。
    次のお弁当の日（今日より後の最初のお弁当の日。締切の後も出す）と、その日の締切・支払い済みの数（合計と品目ごと）を読むだけで出す。
    言葉は「締切」の 1 つだけ（D-67・案1）。新しい注文の受付終了（締切の 15 分前）は ⓘ に書く。作業員の画面は受付終了と取消の期限を分けて出す（特商法）。
    締切の前は「受付中」と「いまの数」、締切の後は「確定」と「合計」（見本の 2 つの形）。
    掲載中でない店は、払い済みの注文がある最初の日を $day['notice'] の字を添えて出し、無ければ $unlisted の字だけを出す。
    お弁当の日が無ければ「次のお弁当の日はまだありません」。「この数で作ります」などの操作は M4 で足す。
    その下に「品目ごと」の行（$items・TomorrowItems・K-10・D-65）。見るだけで、見出しの右の「上限を直す ›」でメニューの一覧へ行く。
    品目は消していない物を全部（休みも）、メニューの並び順で。上限は受付中の全部の日に効くので、次のお弁当の日が無くても・掲載中でない店でも、品目があれば出す。
    行は左に品名（休みの札）とその下に「上限 N 食・残り M 食」／「上限 N 食・売り切れ」／「上限なし」、右にいまの数（PAID）。残りといまの数は次のお弁当の日があるときだけ。
    注文はあるが品目を消した物は、上限の字なしで品名といまの数だけを末尾に出す（合計と食い違わせない）。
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
                <li><span class="grow">締切
                        <x-tip class="tip--start" label="締切のこと">新しい注文は締切の {{ \App\Domain\ServiceDay\CutoffPolicy::ORDERING_ENDS_MINUTES_BEFORE_CUTOFF }} 分前まで。締切の後は数が変わりません</x-tip>
                    </span><span class="num" data-next-cutoff>{{ $day['cutoff'] }}</span></li>
            </ul>
        </section>

        <section aria-labelledby="next-paid">
            <h2 class="section-label" id="next-paid">{{ $day['confirmed'] ? '合計' : 'いまの数' }}</h2>
            <div class="hero-num" data-next-total><b>{{ $day['total'] }}</b><span>食</span></div>
        </section>
    @endif

    @if ($items !== [])
        <section aria-labelledby="items-label" data-items>
            <div class="k-items__head">
                <h2 class="section-label" id="items-label">品目ごと</h2>
                <x-button variant="text" auto :href="route('kitchen.menu')" data-items-edit>上限を直す ›</x-button>
            </div>
            <ul class="list">
                @foreach ($items as $item)
                    <li data-item-row>
                        <span class="grow">
                            <span class="name">{{ $item['name'] }}</span>
                            @if ($item['resting'])
                                <span class="menu-tag">休み中</span>
                            @endif
                            @if ($item['listed'])
                                @php($stock = $item['remaining'] === null ? null : ($item['remaining'] === 0 ? '売り切れ' : '残り ' . $item['remaining'] . ' 食'))
                                {{-- 「・」の前後に空きを入れないよう 1 行に置く --}}
                                {{-- blade-formatter-disable --}}
                                <span class="meta" data-item-limit>{{ $item['limit'] === null ? '上限なし' : '上限 ' . $item['limit'] . ' 食' }}@if ($stock !== null)・<b>{{ $stock }}</b>@endif</span>
                                {{-- blade-formatter-enable --}}
                            @endif
                        </span>
                        @if ($item['count'] !== null)
                            <span class="count">{{ $item['count'] }}<span class="unit">食</span></span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
