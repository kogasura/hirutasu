{{--
  注文者のメニュー（G-01・/g/<QR のトークン>・設計書 §13-2・見本 ref/guest-mockup の m1・m2・m6・m8）。
  上: 試験中の帯（launched が true でない間だけ）・サービス名・現場名・店。
  中: お弁当の日（GET のリンク・受付中の近い 5 件のうち品目のある日だけ・無ければ出さない）→ 掛け紙の帯 → 受付終了と取消の期限 → 品目と数量 → 申込みの内容（特商法 12 条の 6）→ 承諾の文。
  受付中の日が無いとき・品目のある日が無いときは、空の画面（m6）。品目の無い日を ?date= で直に開いたときは、その日の空の画面。下に直近の注文（端末の localStorage・JS があるときだけ）と、表記とプライバシー。
  数量・合計・申込みの内容は public/js/app.js の orderForm・orderItem・orderLine が端末の中で計算する。
  JS が無ければ合計は 0 のまま。数は打って送れる（送るのはサーバーが確かめる）。
  「決済へ」の form と、受付終了の後に押した知らせ（m4）・数の誤り（m5）は M3 の計画 PR-8 で足す。
  日のリンクは同じパスへの ?date=… だけ（トークンを画面に書かない）。
  <meta> の noindex は layouts.app が、X-Robots-Tag: noindex は MenuController が付ける（§9-10）。
--}}
@extends('layouts.app')

@section('title', $site->name)

@section('body')
    @unless ($launched)
        <p class="g-trial"><svg class="ico ico--sm" aria-hidden="true"><use href="#i-alert"/></svg>試験中（お金は動きません）</p>
    @endunless
    <header class="g-head">
        <p class="g-brand">昼タス</p>
        <h1>{{ $site->name }}</h1>
        <p class="g-maker">調理・お届け：{{ $kitchen->name }}</p>
    </header>
    <main class="content">
        @if ($menu['day'] === null)
            <div class="g-empty">
                <svg class="ico" aria-hidden="true"><use href="#i-clock"/></svg>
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
            <div class="kakegami"><span class="day">{{ $day['label'] }}</span>@if ($day['when'] !== null)<span class="when">{{ $day['when'] }}</span>@endif</div>
            <dl class="g-terms">
                <div><dt>受付終了</dt><dd class="num">{{ $day['orderingEnds'] }}</dd></div>
                <div><dt>取消の期限</dt><dd class="num">{{ $day['cancelableUntil'] }}</dd></div>
            </dl>
            @if ($menu['items'] === [])
                <div class="g-empty">
                    <svg class="ico" aria-hidden="true"><use href="#i-clock"/></svg>
                    <p class="g-big">この日に頼めるお弁当はありません</p>
                </div>
            @else
                <div class="g-submit" x-data="orderForm">
                    <ul class="list g-items">
                        @foreach ($menu['items'] as $item)
                            <li x-data="orderItem" data-item-id="{{ $item['id'] }}" data-price="{{ $item['price'] }}" x-bind:class="rowClass">
                                @if ($item['photoUrl'] !== null)
                                    <img class="photo photo--md" src="{{ $item['photoUrl'] }}" alt="" loading="lazy">
                                @else
                                    <span class="photo photo--md" aria-hidden="true"></span>
                                @endif
                                <div class="g-item-body">
                                    <span class="name g-item-name" id="g-item-{{ $item['id'] }}">{{ $item['name'] }}</span>
                                    <span class="g-price"><span class="num">{{ number_format($item['price']) }}</span> 円</span>
                                    <div class="g-qty" role="group" aria-labelledby="g-item-{{ $item['id'] }}">
                                        <button class="g-qty-btn" type="button" aria-label="1 つ減らす" aria-disabled="true" x-on:click="decrease" x-bind:aria-disabled="minusOff"><svg class="ico" aria-hidden="true"><use href="#i-minus"/></svg></button>
                                        <input class="g-qty-in" type="number" name="qty[{{ $item['id'] }}]" inputmode="numeric" min="0" max="99" value="0" aria-label="数" x-bind:value="countText" x-on:input="typed">
                                        <button class="g-qty-btn" type="button" aria-label="1 つ増やす" x-on:click="increase" x-bind:aria-disabled="plusOff"><svg class="ico" aria-hidden="true"><use href="#i-plus"/></svg></button>
                                        <span class="g-unit">食</span>
                                    </div>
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
                        <dl class="g-kv">
                            <div><dt>数量</dt><dd>1 品目 1〜99 食</dd></div>
                            <div><dt>支払</dt><dd>カードで前払い</dd></div>
                            <div><dt>お届け</dt><dd>{{ $day['label'] }}の午前中・この現場</dd></div>
                            <div><dt>受付終了</dt><dd>{{ $day['orderingEnds'] }}</dd></div>
                            <div><dt>取消</dt><dd>{{ $day['cancelableUntil'] }} まで・全額を返金</dd></div>
                        </dl>
                        <p class="g-seller">販売：{{ $seller->trade_name }}／調理・お届け：{{ $kitchen->name }}</p>
                    </section>
                    <p class="g-consent">ご注文の承諾のお知らせは、この後の画面でお渡しします（保存・印刷で控えられます）</p>
                </div>
            @endif
        @endif
        <section x-data="recentOrders" data-order-url="{{ url('/g/order') }}" aria-labelledby="g-recent-label" hidden x-bind:hidden="noOrders">
            <h2 class="section-label" id="g-recent-label">直近の注文</h2>
            <ul class="list g-links">
                <template x-for="order in orders">
                    <li x-data="recentOrder"><a x-bind:href="orderHref"><span class="grow" x-text="orderLabel"></span><svg class="ico" aria-hidden="true"><use href="#i-chevron"/></svg></a></li>
                </template>
            </ul>
        </section>
        <footer class="g-foot">
            <a href="{{ route('public.guest.legal') }}">特定商取引法に基づく表記</a>
            <a href="{{ route('public.guest.privacy') }}">プライバシー</a>
            <p>昼タス</p>
        </footer>
    </main>
@endsection
