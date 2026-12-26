{{--
  注文者のメニュー（G-01・/g/<QR のトークン>・設計書 §13-2・見本 ref/guest-mockup の m1・m2・m6・m8）。
  上: 試験中の帯（launched が true でない間だけ）・サービス名・現場名・店。
  中: お弁当の日（GET のリンク・受付中の 6 日先までの近い 5 件のうち品目のある日だけ・無ければ出さない）→ 日のカード（弁当屋の画面の k-day と同じ形・日付と、小さい字の受付終了と取消の期限）→ 品目と数量 → 申込みの内容（品目×数・合計・お届け・D-76）。
  品目を出すときは、お弁当の日の上にキャンペーンの帯（D-114・現場で出すと決めた間だけ・値段の比べは書かない）。
  受付中の日が無いとき・品目のある日が無いときは、空の画面（m6）。品目の無い日を ?date= で直に開いたときは、その日の空の画面。下に直近の注文（端末の localStorage・JS があるときだけ）と、表記とプライバシー。
  数量・合計・申込みの内容は public/js/order.js の orderForm・orderItem・orderLine が端末の中で計算する。
  品目ごとの 1 日の上限（D-65）: 残り 5 個以下で「残り N 個」、0 で「売り切れ」の札（GuestMenu・DailyLimit::label）。
  数の欄の最大は残りと 99 の小さい方（行の data-qty-max と欄の max）。売り切れは欄を disabled にして送らない（−／＋も止める）。
  JS が無ければ合計は 0 のまま。数は打って送れる（送るのはサーバーが確かめる）。
  「決済へ」（M3 の計画 PR-8）: form は申込みの内容の下の 1 つ（id=g-order）。数の欄は form 属性でその form に入れる。
  送る先は今の URL（action=""・トークンを画面に書かない）。押した瞬間に「送っています」にする（x-action-form・見本 m3）。
  送るのは日付（service_date）・全部の品目の数（qty[品目の id]・0 は選んでいない）・承諾の文の版（consent_version・今は文を出さない版・D-76）。
  作れなかったときはメニューへ戻り、上に理由を出す（session の orderRefused・見本 m4）。
  数の誤り（JS が無い端末で 120 など）は、打った数を残してその品目の下に出す（見本 m5）。数の誤りのほかは「決済へ」の上に出す。
  日のリンクは同じパスへの ?date=… だけ（トークンを画面に書かない）。
  <meta> の noindex は layouts.app が、X-Robots-Tag: noindex は MenuController が付ける（§9-10）。
--}}
@extends('layouts.app')

@section('title', $site->name)

@section('body')
    @unless ($launched)
        <p class="g-trial"><svg class="ico ico--sm" aria-hidden="true">
                <use href="#i-alert" />
            </svg>試験中（お金は動きません）</p>
    @endunless
    <header class="g-head">
        <p class="g-brand"><img src="{{ \App\Support\Assets::url('images/logo-compact.svg') }}" alt="ひるたす" width="112" height="32"></p>
        <h1>{{ $site->name }}</h1>
        <p class="g-maker">調理・お届け：{{ $kitchen->name }}</p>
    </header>
    <main class="content">
        @if (is_string(session('orderRefused')))
            <div class="notice notice--alert" role="alert"><svg class="ico" aria-hidden="true">
                    <use href="#i-alert" />
                </svg><span class="grow">{{ session('orderRefused') }}</span></div>
        @endif
        @if ($campaign !== null && $menu['items'] !== [])
            {{-- 字と添え字の間に空白を入れない。整形の道具に折らせない --}}
            {{-- blade-formatter-disable-next-line --}}
            <p class="g-campaign"><span>{{ $campaign['text'] }}</span>@if ($campaign['until'] !== null)<span class="num">{{ $campaign['until'] }}</span>@endif</p>
        @endif
        @if ($menu['day'] === null)
            <div class="g-empty">
                <svg class="ico" aria-hidden="true">
                    <use href="#i-clock" />
                </svg>
                <p class="g-big">いま受け付けているお弁当の日はありません</p>
            </div>
        @else
            @php($day = $menu['day'])
            @if ($menu['days'] !== [])
                <nav aria-label="お弁当の日">
                    <ul class="g-days">
                        @foreach ($menu['days'] as $link)
                            <li><a class="g-day num" href="?date={{ $link['date'] }}" @if ($link['current']) aria-current="date" @endif>{{ $link['label'] }}</a></li>
                        @endforeach
                    </ul>
                </nav>
            @endif
            {{-- Feature テスト（GuestMenuTest）が字の並び（空白なし）で比べる。整形の道具に折らせない --}}
            {{-- blade-formatter-disable --}}
            <section class="k-day" aria-labelledby="g-day">
                <div class="k-day__top">
                    <div>
                        <h2 class="k-day__when" id="g-day">{{ $day['when'] !== null ? $day['when'] . 'のお弁当' : 'お弁当の日' }}</h2>
                        <p class="k-day__date">{{ $day['label'] }}</p>
                    </div>
                </div>
                <dl class="g-terms">
                    <div><dt>受付終了</dt><dd class="num">{{ $day['orderingEnds'] }}</dd></div>
                    <div><dt>取消の期限（取り消すと、代金はいただきません）</dt><dd class="num">{{ $day['cancelableUntil'] }}</dd></div>
                </dl>
            </section>
            {{-- blade-formatter-enable --}}
            @if ($menu['items'] === [])
                <div class="g-empty">
                    <svg class="ico" aria-hidden="true">
                        <use href="#i-clock" />
                    </svg>
                    <p class="g-big">この日に頼めるお弁当はありません</p>
                </div>
            @else
                <div class="g-submit" x-data="orderForm">
                    <ul class="list g-items">
                        @foreach ($menu['items'] as $item)
                            @php($soldOut = $item['max'] === 0)
                            @php($typed = $soldOut ? null : old('qty.' . $item['id']))
                            @php($qtyError = $errors->first('qty.' . $item['id']))
                            <li x-data="orderItem" data-item-id="{{ $item['id'] }}" data-price="{{ $item['price'] }}" data-qty-max="{{ $item['max'] }}" x-bind:class="rowClass">
                                @if ($item['photoUrl'] !== null)
                                    <img class="photo photo--md" src="{{ $item['photoUrl'] }}" alt="" loading="lazy">
                                @else
                                    <span class="photo photo--md" aria-hidden="true"></span>
                                @endif
                                <div class="g-item-body">
                                    <span class="name g-item-name" id="g-item-{{ $item['id'] }}">{{ $item['name'] }}</span>
                                    <span class="g-price"><span class="num">{{ number_format($item['price']) }}</span> 円</span>
                                    @if ($item['stock'] !== null)
                                        <span class="g-stock">{{ $item['stock'] }}</span>
                                    @endif
                                    <div class="g-qty" role="group" aria-labelledby="g-item-{{ $item['id'] }}">
                                        <button class="g-qty-btn" type="button" aria-label="1 つ減らす" aria-disabled="true" x-on:click="decrease" x-bind:aria-disabled="minusOff"><svg class="ico" aria-hidden="true">
                                                <use href="#i-minus" />
                                            </svg></button>
                                        <input class="g-qty-in" type="number" name="qty[{{ $item['id'] }}]" form="g-order" inputmode="numeric" min="0" max="{{ $item['max'] }}" value="{{ is_string($typed) && $typed !== '' ? $typed : '0' }}" aria-label="数" @if ($soldOut) disabled @endif @if ($qtyError !== '') aria-invalid="true" aria-describedby="g-item-{{ $item['id'] }}-err" @endif x-bind:value="countText" x-on:input="typed">
                                        <button class="g-qty-btn" type="button" aria-label="1 つ増やす" @if ($soldOut) aria-disabled="true" @endif x-on:click="increase" x-bind:aria-disabled="plusOff"><svg class="ico" aria-hidden="true">
                                                <use href="#i-plus" />
                                            </svg></button>
                                        <span class="g-unit">食</span>
                                    </div>
                                    @if ($qtyError !== '')
                                        <p class="error" id="g-item-{{ $item['id'] }}-err">＊{{ $qtyError }}</p>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <section class="g-summary" aria-labelledby="g-summary-label">
                        <h2 class="section-label" id="g-summary-label">申込みの内容</h2>
                        <ul class="g-lines">
                            <li x-bind:hidden="anyChosen"><span>まだ選んでいません</span></li>
                            @foreach ($menu['items'] as $item)
                                <li x-data="orderLine" data-item-id="{{ $item['id'] }}" hidden x-bind:hidden="lineHidden"><span>{{ $item['name'] }} × <span class="num" x-text="lineCount">0</span></span><span class="num"><span x-text="lineAmount">0</span> 円</span></li>
                            @endforeach
                        </ul>
                        <p class="g-total"><span class="g-total-label">合計</span><b class="num" x-text="totalText">0</b><span>円（税込・送料込み）</span></p>
                        {{-- Feature テスト（GuestMenuTest）が字の並び（空白なし）で比べる。整形の道具に折らせない --}}
                        {{-- blade-formatter-disable --}}
                        <dl class="g-kv">
                            <div><dt>お届け</dt><dd>{{ $day['label'] }}の午前中・この現場</dd></div>
                        </dl>
                        {{-- blade-formatter-enable --}}
                    </section>
                    @php($orderError = $errors->first('qty') ?: $errors->first('service_date') ?: $errors->first('consent_version'))
                    <x-action-form id="g-order" action="" submit="決済へ">
                        <input type="hidden" name="service_date" value="{{ $day['date'] }}">
                        <input type="hidden" name="consent_version" value="{{ config('hirutasu.consent.guest_notice_version') }}">
                        @if ($orderError !== '')
                            <p class="error" role="alert">＊{{ $orderError }}</p>
                        @endif
                    </x-action-form>
                </div>
            @endif
        @endif
        <section x-data="recentOrders" data-order-url="{{ url('/g/order') }}" aria-labelledby="g-recent-label" hidden x-bind:hidden="noOrders">
            <h2 class="section-label" id="g-recent-label">直近の注文</h2>
            <ul class="list g-links">
                <template x-for="order in orders">
                    <li x-data="recentOrder"><a x-bind:href="orderHref"><span class="grow" x-text="orderLabel"></span><svg class="ico" aria-hidden="true">
                                <use href="#i-chevron" />
                            </svg></a></li>
                </template>
            </ul>
        </section>
        <footer class="g-foot">
            <a href="{{ route('public.guest.legal') }}">特定商取引法に基づく表記</a>
            <a href="{{ route('public.guest.privacy') }}">プライバシー</a>
            <p>ひるたす</p>
        </footer>
    </main>
@endsection
