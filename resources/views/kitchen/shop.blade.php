{{--
    お店（設計書 §13-2・§6-2 K-3・K-9・D-63・見本 hirutasu-vendor.html の「お店の情報」）。
    「営業日」と「お店の情報」を白いカード（.k-card）に分ける。上の「営業日」のカードは営業日のカレンダー（kitchen.partials.calendar）、下の「お店の情報」のカードは form（PRG）。
    営業する曜日は毎週の休みの画面（/kitchen/shop/weekdays）、日ごとの営業・休みは日の画面（/kitchen/shop/days/{date}）で決める（D-63）。
    いまのお店（状態・公開・公開の切り替え）と運営の連絡先は外した（D-62）。お店を始める入口は今日の画面の帯（/kitchen/start）。
    紹介文の欄は高さを固定し、大きさを変えさせない（.input--intro・D-62）。rows="8" は CSS が読めないときの保険。
    ログアウトは右上の店の名前から開く（layouts.partials.shopname）。
--}}
@extends('layouts.kitchen')

@use('App\Domain\Geo\Prefecture')

{{-- 長い行を折らない設定で 1 行に詰まるので外す --}}
{{-- blade-formatter-disable --}}
@php
    $prefecture = old('prefecture', $kitchen->prefecture);
    $prefecture = is_scalar($prefecture) ? (string) $prefecture : '';
    $intro = old('intro', $kitchen->intro);
    $intro = is_string($intro) ? $intro : '';
    $prefectureError = $errors->first('prefecture');
    $introError = $errors->first('intro');
@endphp
{{-- blade-formatter-enable --}}

@section('title', 'お店')
@section('heading', 'お店')
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    @include('kitchen.partials.calendar')

    <section class="k-card" aria-labelledby="shop-info">
        <h2 class="k-card__title" id="shop-info">お店の情報</h2>
        <x-action-form :action="route('kitchen.shop.update')" submit="保存する" notice="shop" class="k-card__form">
            @method('PUT')
            <x-field name="name" label="店の名前" :value="$kitchen->name" required autocomplete="organization" maxlength="50" />
            <x-field name="notify_email" label="発注の知らせの宛先" type="email" :value="$kitchen->notify_email" required inputmode="email" autocomplete="email" spellcheck="false" maxlength="254" />
            <x-field name="phone" label="電話" type="tel" :value="$kitchen->phone" inputmode="tel" autocomplete="tel" maxlength="20" class="num" />
            <div class="field">
                <label class="label" for="f-prefecture">都道府県</label>
                <select class="input" id="f-prefecture" name="prefecture" autocomplete="address-level1" @if ($prefectureError !== '') aria-invalid="true" aria-describedby="f-prefecture-err" @endif>
                    <option value="" @selected($prefecture === '')>選んでいない</option>
                    @foreach (Prefecture::codes() as $code)
                        <option value="{{ $code }}" @selected($prefecture === (string) $code)>{{ Prefecture::name($code) }}</option>
                    @endforeach
                </select>
                @if ($prefectureError !== '')
                    <p class="error" id="f-prefecture-err">＊{{ $prefectureError }}</p>
                @endif
            </div>
            <x-field name="address" label="所在地" :value="$kitchen->address" autocomplete="street-address" maxlength="255" />
            <x-field name="hours" label="営業時間" :value="$kitchen->hours" autocomplete="off" maxlength="100" />
            <div class="field">
                <label class="label" for="f-intro">紹介文</label>
                <textarea class="input input--intro" id="f-intro" name="intro" rows="8" autocomplete="off" @if ($introError !== '') aria-invalid="true" aria-describedby="f-intro-err" @endif>{{ $intro }}</textarea>
                @if ($introError !== '')
                    <p class="error" id="f-intro-err">＊{{ $introError }}</p>
                @endif
            </div>
        </x-action-form>
    </section>
@endsection
