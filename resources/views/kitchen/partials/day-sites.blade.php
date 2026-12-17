{{--
    「今日」と「明日」の配達先ごとの内訳（設計書 §13-2・D-73）。$sites は DaySites::of の戻り。注文が無ければ何も出さない。
    配達先ごとに 1 枚の白い面。上の段に現場の名前・住所と食数・袋の数（注文の数。受取番号は 1 日の中で飛ぶので、番号では数えられない・D-80）、その下に「地図で開く」（Google マップの道順・§12-4）、下に注文ごとの受取番号と品目 × 数。
    今日の画面で作り終えた後（$progress の cooked）は、面の下に「届けました」。押した後は「配達完了」と「取り消す」（2 回押し・K-11）。
    渡す物: $sites・$progress（DayProgress::of）・$date・$isToday
    料理の写真と、お客さんの情報は出さない（D-41・D-42）。
--}}
@if ($sites !== [])
    <section class="k-block" aria-labelledby="sites-label" data-sites>
        <h2 class="section-label k-block__title" id="sites-label">配達先ごと</h2>
        @foreach ($sites as $site)
            <div class="k-panel k-site" role="group" aria-labelledby="site-{{ $site['siteId'] }}" data-site-row>
                <div class="k-site__top">
                    <div>
                        <h3 class="k-site__name" id="site-{{ $site['siteId'] }}">{{ $site['name'] }}</h3>
                        <p class="k-site__address">{{ $site['address'] }}</p>
                    </div>
                    <div class="k-site__counts">
                        <span class="count">{{ $site['total'] }}<span class="unit">食</span></span>
                        <span class="k-site__bags"><span class="num">{{ count($site['orders']) }}</span> 袋</span>
                    </div>
                </div>
                <x-button class="k-site__map" variant="outline" :href="$site['mapUrl']" target="_blank" rel="noopener noreferrer" data-site-map><svg class="ico" aria-hidden="true">
                        <use href="#i-map" />
                    </svg>地図で開く<span class="sr">（{{ $site['name'] }}への道順・Google マップ）</span></x-button>
                <ul class="k-site__orders">
                    @foreach ($site['orders'] as $order)
                        <li data-site-order>
                            <b class="num k-site__no">{{ $order['receiptNumber'] }}</b>
                            <span>
                                @foreach ($order['lines'] as $line)
                                    <span class="k-site__line">{{ $line['name'] }} × <span class="num">{{ $line['quantity'] }}</span></span>
                                @endforeach
                            </span>
                        </li>
                    @endforeach
                </ul>
                @if ($isToday && $progress !== null && in_array($site['siteId'], $progress['delivered'], true))
                    <p class="k-site__done" data-site-done><svg class="ico ok" aria-hidden="true">
                            <use href="#i-check" />
                        </svg>配達完了</p>
                    <x-confirm-twice :action="route('kitchen.day.deliver', ['date' => $date, 'site' => $site['siteId']])" label="取り消す" confirm="もう一度押すと取り消します" variant="text"><input type="hidden" name="undo" value="1"></x-confirm-twice>
                @elseif ($isToday && $progress !== null && $progress['cooked'])
                    <x-action-form :action="route('kitchen.day.deliver', ['date' => $date, 'site' => $site['siteId']])" submit="届けました" data-deliver />
                @endif
            </div>
        @endforeach
    </section>
@endif
