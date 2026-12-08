{{--
    お店（設計書 §13-2・§6-2 K-3・K-9・D-63・見本 hirutasu-vendor.html の「お店の情報」）。
    「営業日」と「注文の締切」と「お店の情報」を白いカード（.k-card）に分ける。上の「営業日」のカードは営業日のカレンダー（kitchen.partials.calendar）、下の 2 枚は今の値を見せるだけ。
    「注文の締切」のカード（D-67・C-8）は決まり（「前日 12:00」）と、次のお弁当の日の締切（「あした 12/9（水）のお弁当は 12/8（火）12:00 まで」・お弁当の日が無ければ出さない）。
    見出しの右の「編集する」から締切を編集する画面（/kitchen/shop/cutoff・kitchen.shop-cutoff）へ。保存するとここへ戻り、カードの頭に「保存しました」を出す。
    お店の情報を直すのは見出しの右の「編集する」から開く画面（/kitchen/shop/edit・kitchen.shop-edit）。保存するとここへ戻り、カードの頭に「保存しました」を出す。
    営業する曜日は毎週の休みの画面（/kitchen/shop/weekdays）、日ごとの営業・休みは日の画面（/kitchen/shop/days/{date}）で決める（D-63）。
    いまのお店（状態・公開・公開の切り替え）と運営の連絡先は外した（D-62）。お店を始める入口は今日の画面の帯（/kitchen/start）。
    空の欄は「入れていない」（都道府県は「選んでいない」）と出す。紹介文は改行と行頭の字下げをそのまま見せる。
    ログアウトは右上の店の名前から開く（layouts.partials.shopname）。
--}}
@extends('layouts.kitchen')

@use('App\Domain\Geo\Prefecture')
@use('App\Domain\Text\JpText')

{{-- 長い行を折らない設定で 1 行に詰まるので外す --}}
{{-- blade-formatter-disable --}}
@php
    $blank = '入れていない';
    $infoRows = [
        '店の名前' => $kitchen->name,
        '発注の知らせの宛先' => $kitchen->notify_email,
        '電話' => $kitchen->phone,
        '都道府県' => $kitchen->prefecture !== null ? Prefecture::name($kitchen->prefecture) : null,
        '所在地' => $kitchen->address,
        '営業時間' => $kitchen->hours,
    ];
@endphp
{{-- blade-formatter-enable --}}

@section('title', 'お店')
@section('heading', 'お店')
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    @include('kitchen.partials.calendar')

    <section class="k-card" aria-labelledby="shop-cutoff">
        <div class="k-card__head">
            <h2 class="k-card__title" id="shop-cutoff">注文の締切</h2>
            <x-button variant="outline" auto :href="route('kitchen.shop.cutoff')"><span class="sr">注文の締切を</span>編集する</x-button>
        </div>
        <x-notice for="cutoff" />
        <dl class="k-cutoff">
            <div>
                <dt>締切</dt>
                <dd><span class="k-cutoff__value">{{ $cutoffRule }}</span>
                    @if ($cutoffUntil !== null)
                        <span class="k-cutoff__until">{{ $cutoffUntil }}</span>
                    @endif
                </dd>
            </div>
        </dl>
    </section>

    <section class="k-card" aria-labelledby="shop-info">
        <div class="k-card__head">
            <h2 class="k-card__title" id="shop-info">お店の情報</h2>
            <x-button variant="outline" auto :href="route('kitchen.shop.edit')"><span class="sr">お店の情報を</span>編集する</x-button>
        </div>
        <x-notice for="shop" />
        <dl class="k-info">
            @foreach ($infoRows as $label => $value)
                <div>
                    <dt>{{ $label }}</dt>
                    <dd @class(['num' => $label === '電話'])>{{ JpText::isBlank((string) $value) ? ($label === '都道府県' ? '選んでいない' : $blank) : $value }}</dd>
                </div>
            @endforeach
            <div>
                <dt>紹介文</dt>
                <dd @class([
                    'k-info__intro' => !JpText::isBlank((string) $kitchen->intro),
                ])>{{ JpText::isBlank((string) $kitchen->intro) ? $blank : $kitchen->intro }}</dd>
            </div>
        </dl>
    </section>
@endsection
