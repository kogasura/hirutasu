{{--
    現場を作る・直す（設計書 §13-2・O-1・O-5）。$site が null なら作る、あれば直す。
    都道府県は Prefecture の選択。加算額は 0〜10,000 円の整数（作るときの既定は 0）。
--}}
@extends('layouts.ops')

@php
    $editing = $site !== null;
    $prefectureKey = 'prefecture';
    $prefectureError = $errors->first($prefectureKey);
    $prefectureCurrent = old($prefectureKey, $site?->prefecture);
    $prefectureCurrent = is_scalar($prefectureCurrent) ? (string) $prefectureCurrent : '';
@endphp

@section('title', $editing ? '現場を直す' : '現場を作る')
@section('heading', $editing ? '現場を直す' : '現場を作る')
@section('back_url', $editing ? route('ops.sites.show', $site) : route('ops.sites.index'))
@section('back_label', $editing ? $site->name : '現場')

@section('content')
    <x-action-form :action="$editing ? route('ops.sites.update', $site) : route('ops.sites.store')" :submit="$editing ? '保存する' : '現場を作る'" class="content">
        @if ($editing)
            @method('PUT')
        @endif
        <x-field name="name" label="現場名" required maxlength="100" autocomplete="off" :value="$site?->name" />
        <div class="field">
            <label class="label" for="f-prefecture">都道府県<span class="req">必須</span></label>
            <select
                class="input"
                id="f-prefecture"
                name="prefecture"
                required
                @if ($prefectureError !== '') aria-invalid="true" aria-describedby="f-prefecture-err" @endif
            >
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
        <x-field name="delivery_note" label="配達の申し送り" maxlength="1000" autocomplete="off" :value="$site?->delivery_note" />
        <x-field name="markup" label="加算額（円）" required inputmode="numeric" autocomplete="off" class="num" :value="$site?->markup ?? 0" />
    </x-action-form>
@endsection
