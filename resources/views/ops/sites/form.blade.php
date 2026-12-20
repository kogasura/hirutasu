{{--
    現場を作る・直す（設計書 §13-2・O-1・O-5・admin-design S-20〜S-22）。$site が null なら作る、あれば直す。
    都道府県は Prefecture の選択。加算額は 0〜10,000 円の整数（作るときの既定は 0）。
    欄は縦に 1 列・幅 560px まで。都道府県と加算額の欄は短くする（ops.css の .ops-input-short）。
    送るボタンの横に「やめる」（作るときは一覧へ、直すときは詳細へ）。
--}}
@extends('layouts.ops')

@php
    $editing = $site !== null;
    $cancelUrl = $editing ? route('ops.sites.show', $site) : route('ops.sites.index');
    $prefectureError = $errors->first('prefecture');
    $prefectureCurrent = old('prefecture', $site?->prefecture);
    $prefectureCurrent = is_scalar($prefectureCurrent) ? (string) $prefectureCurrent : '';
@endphp

@section('title', $editing ? '現場を直す' : '現場を作る')
@section('heading', $editing ? '現場を直す' : '現場を作る')
@section('back_url', $cancelUrl)
@section('back_label', $editing ? $site->name : '現場の一覧')

@section('content')
    <x-action-form :action="$editing ? route('ops.sites.update', $site) : route('ops.sites.store')" :submit="$editing ? '保存する' : '現場を作る'" class="content">
        @if ($editing)
            @method('PUT')
        @endif
        <x-field name="name" label="現場名" required maxlength="100" autocomplete="off" :value="$site?->name" />
        <div class="field">
            <label class="label" for="f-prefecture">都道府県<span class="req">必須</span></label>
            <select
                class="input ops-input-short"
                id="f-prefecture"
                name="prefecture"
                required
                @if ($prefectureError !== '') aria-invalid="true" aria-describedby="f-prefecture-err" @endif>
                <option value="" @selected($prefectureCurrent === '')>選んでください</option>
                @foreach ($prefectures as $code => $prefectureName)
                    <option value="{{ $code }}" @selected($prefectureCurrent === (string) $code)>{{ $prefectureName }}</option>
                @endforeach
            </select>
            @if ($prefectureError !== '')
                <p class="error" id="f-prefecture-err">＊{{ $prefectureError }}</p>
            @endif
        </div>
        <x-field name="address" label="住所" required maxlength="255" autocomplete="off" :value="$site?->address" />
        <x-field name="delivery_note" label="配達の申し送り" optional maxlength="1000" autocomplete="off" :value="$site?->delivery_note" />
        <x-field name="markup" label="1 食ごとの加算額（円）" required inputmode="numeric" autocomplete="off" class="num ops-input-short" :value="$site?->markup ?? 0" />
        <x-slot:beside>
            <x-button :href="$cancelUrl" variant="text">やめる</x-button>
        </x-slot:beside>
    </x-action-form>
@endsection
