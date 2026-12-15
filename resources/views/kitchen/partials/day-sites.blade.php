{{--
    「今日」と「明日」の配達先ごとの内訳（設計書 §13-2・K-12）。$sites は DaySites::of の戻り。注文が無ければ何も出さない。
    配達先ごとに 1 枚の白い面。上の段に現場の名前・住所と食数、下に注文ごとの受取番号（No.）と品目 × 数。
    料理の写真と、お客さんの情報は出さない（D-41・D-42）。
--}}
@if ($sites !== [])
    <section class="k-block" aria-labelledby="sites-label" data-sites>
        <h2 class="section-label k-block__title" id="sites-label">配達先ごと</h2>
        @foreach ($sites as $site)
            <div class="k-panel k-site" data-site-row>
                <div class="k-site__top">
                    <div class="grow">
                        <h3 class="k-site__name">{{ $site['name'] }}</h3>
                        <p class="k-site__address">{{ $site['address'] }}</p>
                    </div>
                    <span class="count">{{ $site['total'] }}<span class="unit">食</span></span>
                </div>
                <ul class="k-site__orders">
                    @foreach ($site['orders'] as $order)
                        <li data-site-order>
                            <b class="num k-site__no">No.{{ $order['receiptNo'] }}</b>
                            <span class="grow">
                                @foreach ($order['lines'] as $line)
                                    <span class="k-site__line">{{ $line['name'] }} × <span class="num">{{ $line['quantity'] }}</span></span>
                                @endforeach
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </section>
@endif
