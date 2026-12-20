{{--
    店の情報を直す（GET /ops/kitchens/{kitchen}/edit・admin-design K-20〜K-25・設計書 O-23・D-85）。
    項目は弁当屋の「お店の情報を編集」（kitchen/shop-edit）と同じ 7 つと、運営者だけの写真の上限。決まりは Ops\KitchenRequest。
    電話は、お店を始めた後（DRAFT でない店）は必須。DRAFT の店では「（任意）」を付ける。
    欄は縦に 1 列・幅 560px まで。電話・都道府県・写真の上限の欄は短くする（ops.css の .ops-input-short）。
    紹介文の欄は高さを固定し、大きさを変えさせない（.input--intro・D-62）。rows="8" は CSS が読めないときの保険。
    保存する（PUT）と店の詳細へ戻る（PRG）。送るボタンの横に「やめる」（店の詳細へ）。
--}}
@extends('layouts.ops')

@use('App\Domain\Geo\Prefecture')
@use('App\Domain\Kitchen\KitchenStatus')
@use('App\Services\Ops\KitchenDirectory')

{{-- 長い行を折らない設定で 1 行に詰まるので外す --}}
{{-- blade-formatter-disable --}}
@php
    $shopName = KitchenDirectory::displayName($kitchen);
    $phoneRequired = $kitchen->status !== KitchenStatus::Draft;
    $prefecture = old('prefecture', $kitchen->prefecture);
    $prefecture = is_scalar($prefecture) ? (string) $prefecture : '';
    $intro = old('intro', $kitchen->intro);
    $intro = is_string($intro) ? $intro : '';
    $prefectureError = $errors->first('prefecture');
    $introError = $errors->first('intro');
@endphp
{{-- blade-formatter-enable --}}

@section('title', $shopName . 'の情報を直す')
@section('heading', $shopName . 'の情報を直す')
@section('back_url', route('ops.kitchens.show', $kitchen))
@section('back_label', $shopName)

@section('content')
    <x-action-form :action="route('ops.kitchens.update', $kitchen)" submit="保存する" class="content">
        @method('PUT')
        <x-field name="name" label="店の名前" :value="$kitchen->name" required autocomplete="off" maxlength="50" />
        <x-field name="notify_email" label="発注の知らせの宛先" type="email" :value="$kitchen->notify_email" required inputmode="email" autocomplete="off" spellcheck="false" maxlength="254" />
        <x-field name="phone" label="電話" type="tel" :value="$kitchen->phone" :required="$phoneRequired" :optional="!$phoneRequired" inputmode="tel" autocomplete="off" maxlength="20" class="num ops-input-short" />
        <div class="field">
            {{-- blade-formatter-disable-next-line --}}
            <label class="label" for="f-prefecture">都道府県<span class="opt">（任意）</span></label>
            <select class="input ops-input-short" id="f-prefecture" name="prefecture" autocomplete="off" @if ($prefectureError !== '') aria-invalid="true" aria-describedby="f-prefecture-err" @endif>
                <option value="" @selected($prefecture === '')>選んでいない</option>
                @foreach (Prefecture::codes() as $code)
                    <option value="{{ $code }}" @selected($prefecture === (string) $code)>{{ Prefecture::name($code) }}</option>
                @endforeach
            </select>
            @if ($prefectureError !== '')
                <p class="error" id="f-prefecture-err">＊{{ $prefectureError }}</p>
            @endif
        </div>
        <x-field name="address" label="所在地" :value="$kitchen->address" optional autocomplete="off" maxlength="255" />
        <x-field name="hours" label="営業時間" :value="$kitchen->hours" optional autocomplete="off" maxlength="100" />
        <div class="field">
            {{-- blade-formatter-disable-next-line --}}
            <label class="label" for="f-intro">紹介文<span class="opt">（任意）</span></label>
            <textarea class="input input--intro" id="f-intro" name="intro" rows="8" autocomplete="off" @if ($introError !== '') aria-invalid="true" aria-describedby="f-intro-err" @endif>{{ $intro }}</textarea>
            @if ($introError !== '')
                <p class="error" id="f-intro-err">＊{{ $introError }}</p>
            @endif
        </div>
        <x-field name="image_quota" label="写真の上限（枚）" :value="$kitchen->image_quota" required inputmode="numeric" autocomplete="off" class="num ops-input-short" />
        <x-slot:beside>
            <x-button :href="route('ops.kitchens.show', $kitchen)" variant="text">やめる</x-button>
        </x-slot:beside>
    </x-action-form>
@endsection
