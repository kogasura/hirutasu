{{--
    お店の情報を直す（設計書 §13-2・§6-2 K-3）。お店の画面の「お店の情報」のカードの「編集する」から開く。頭の道は「お店 › お店の情報」（D-117）。
    保存する（PUT /kitchen/shop・PRG）とお店の画面へ戻り、「お店の情報」のカードに「保存しました」を出す。誤りのときはこの画面へ戻す（ShopRequest）。
    紹介文の欄は高さを固定し、大きさを変えさせない（.input--intro・D-62）。rows="8" は CSS が読めないときの保険。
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

@section('title', 'お店の情報を編集')
@section('heading', 'お店の情報')
@section('crumbs')
    <x-crumbs :items="[['お店', route('kitchen.shop')]]" current="お店の情報" />
@endsection
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    <x-action-form :action="route('kitchen.shop.update')" submit="保存する" class="content">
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
@endsection
