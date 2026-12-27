{{-- 毎週の休み（設計書 §6-2 K-9・§13-2・D-63）。お店の画面のカレンダーの下から開く。
     休む曜日（月〜日の 7 行）にチェックを入れて保存する（PUT・PRG）。チェックが無い曜日は毎週営業する。
     曜日を休みにしても、その曜日の PAID か PENDING の注文がある日は受付を続ける（D-45）。日ごとの例外（臨時営業・臨時休業）は残る。
     頭の道は「お店 › 毎週の休み」（D-117）。 --}}
@extends('layouts.kitchen')

{{-- 長い行を折らない設定で 1 行に詰まるので外す --}}
{{-- blade-formatter-disable --}}
@php
    $weekdayNames = [1 => '月曜', 2 => '火曜', 3 => '水曜', 4 => '木曜', 5 => '金曜', 6 => '土曜', 7 => '日曜'];
    $checkedDays = session()->hasOldInput()
        ? array_map(strval(...), array_filter((array) old('closed_weekdays', []), is_scalar(...)))
        : array_map(strval(...), $closedDays);
    $weekdaysError = $errors->first('closed_weekdays') ?: $errors->first('closed_weekdays.*');
@endphp
{{-- blade-formatter-enable --}}

@section('title', '毎週の休み')
@section('heading', '毎週の休み')
@section('crumbs')
    <x-crumbs :items="[['お店', route('kitchen.shop')]]" current="毎週の休み" />
@endsection
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    <x-action-form :action="route('kitchen.shop.weekdays.update')" submit="保存する" class="content">
        @method('PUT')
        <div class="field" role="group" aria-labelledby="f-closed_weekdays-label" @if ($weekdaysError !== '') aria-describedby="f-closed_weekdays-err" @endif>
            <span class="label" id="f-closed_weekdays-label">休む曜日</span>
            <ul class="list k-weekdays">
                @foreach ($weekdayNames as $isoDay => $dayName)
                    <li><label for="f-closed_weekdays-{{ $isoDay }}"><span class="grow name">{{ $dayName }}</span><input type="checkbox" id="f-closed_weekdays-{{ $isoDay }}" name="closed_weekdays[]" value="{{ $isoDay }}" @checked(in_array((string) $isoDay, $checkedDays, true))></label></li>
                @endforeach
            </ul>
            @if ($weekdaysError !== '')
                <p class="error" id="f-closed_weekdays-err">＊{{ $weekdaysError }}</p>
            @endif
        </div>
    </x-action-form>
@endsection
