{{--
    お店（設計書 §13-2・§6-2 K-3・K-9・見本 hirutasu-vendor.html の「お店の情報」「いまのお店」「運営の連絡先」）。
    いまのお店は状態と公開か。始めた後で止められていない店には「お店を出す」の切り替え（K-16・<x-toggle-form>）を置く。
    切り替えの送り先は今の形の逆の口（出していれば /kitchen/shop/unpublish）。始める前の店には /kitchen/start への口を置く。
    切り替えの無い店（始める前・止められている）にも、古いタブから送ったときの知らせ（for が shop-publish）を出す。
    お店の情報と営業する曜日は 1 つの form で保存する（PRG）。
    運営の連絡先は config の運営のメールがあるときだけ出す。
--}}
@extends('layouts.kitchen')

@use('App\Domain\Geo\Prefecture')
@use('App\Domain\Kitchen\KitchenStatus')
@use('App\Domain\Kitchen\KitchenTransitions')

@php
    $weekdayNames = [1 => '月', 2 => '火', 3 => '水', 4 => '木', 5 => '金', 6 => '土', 7 => '日'];
    $checkedDays = session()->hasOldInput()
        ? array_map(strval(...), array_filter((array) old('business_weekdays', []), is_scalar(...)))
        : array_map(strval(...), $openDays);
    $prefecture = old('prefecture', $kitchen->prefecture);
    $prefecture = is_scalar($prefecture) ? (string) $prefecture : '';
    $intro = old('intro', $kitchen->intro);
    $intro = is_string($intro) ? $intro : '';
    $prefectureError = $errors->first('prefecture');
    $introError = $errors->first('intro');
    $weekdaysError = $errors->first('business_weekdays') ?: $errors->first('business_weekdays.*');
@endphp

@section('title', 'お店')
@section('heading', 'お店')
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    <section aria-labelledby="shop-now">
        <h2 class="section-label" id="shop-now">いまのお店</h2>
        <ul class="list">
            <li><span class="grow">状態</span><span class="state {{ $statusClass }}">{{ $statusLabel }}</span></li>
            <li><span class="grow">公開</span><span>{{ $published ? '公開中' : '公開していない' }}</span></li>
            @if (KitchenTransitions::canPublish($kitchen->status))
                <li>
                    <div class="grow">
                        <span class="name">お店を出す</span>
                        <x-toggle-form :action="$published ? route('kitchen.shop.unpublish') : route('kitchen.shop.publish')" name="published" label="お店を出す" :checked="$published" notice="shop-publish" />
                    </div>
                </li>
            @endif
        </ul>
        @unless (KitchenTransitions::canPublish($kitchen->status))
            @php
                $publishFlash = session('notice');
                $publishNotice = is_array($publishFlash) && ($publishFlash['for'] ?? null) === 'shop-publish' && is_string($publishFlash['text'] ?? null) ? $publishFlash : null;
            @endphp
            @if ($publishNotice !== null)
                <div @class(['notice', 'notice--quiet' => ($publishNotice['tone'] ?? null) === 'quiet', 'notice--alert' => ($publishNotice['tone'] ?? null) === 'alert']) role="status" tabindex="-1" x-data="flashNotice">
                    <span class="grow">{{ $publishNotice['text'] }}</span>
                </div>
            @endif
        @endunless
        @if ($kitchen->status === KitchenStatus::Draft)
            <x-button variant="outline" :href="route('kitchen.start')">お店を始める</x-button>
        @endif
    </section>

    <x-action-form :action="route('kitchen.shop.update')" submit="保存する" notice="shop" class="content">
        @method('PUT')
        <h2 class="section-label">お店の情報</h2>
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
        <x-field name="closed_days_text" label="定休日" :value="$kitchen->closed_days_text" autocomplete="off" maxlength="100" />
        <div class="field">
            <label class="label" for="f-intro">紹介文</label>
            <textarea class="input" id="f-intro" name="intro" rows="5" autocomplete="off" @if ($introError !== '') aria-invalid="true" aria-describedby="f-intro-err" @endif>{{ $intro }}</textarea>
            @if ($introError !== '')
                <p class="error" id="f-intro-err">＊{{ $introError }}</p>
            @endif
        </div>

        <div class="field" role="group" aria-labelledby="f-business_weekdays-label" @if ($weekdaysError !== '') aria-describedby="f-business_weekdays-err" @endif>
            <span class="label" id="f-business_weekdays-label">営業する曜日</span>
            <ul class="list">
                @foreach ($weekdayNames as $isoDay => $dayName)
                    <li><label class="grow" for="f-business_weekdays-{{ $isoDay }}">{{ $dayName }}</label><input type="checkbox" id="f-business_weekdays-{{ $isoDay }}" name="business_weekdays[]" value="{{ $isoDay }}" @checked(in_array((string) $isoDay, $checkedDays, true))></li>
                @endforeach
            </ul>
            @if ($weekdaysError !== '')
                <p class="error" id="f-business_weekdays-err">＊{{ $weekdaysError }}</p>
            @endif
        </div>
    </x-action-form>

    @if ($operatorEmail !== null)
        <section aria-labelledby="shop-help">
            <h2 class="section-label" id="shop-help">運営の連絡先</h2>
            <ul class="list">
                <li><span class="grow">メール</span><a href="mailto:{{ $operatorEmail }}">{{ $operatorEmail }}</a></li>
            </ul>
        </section>
    @endif
@endsection
