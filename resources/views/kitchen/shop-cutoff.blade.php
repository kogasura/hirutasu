{{--
    締切を編集する（D-67・計画 docs/plan/shop-cutoff.md の C-5・C-6・C-8）。お店の画面の「注文の締切」のカードの「編集する」から開く。頭の道は「お店 › 締切を編集」（D-117）。
    「当日」「前日」「2 日前」の radio（name="cutoff_days_before"）と、6:00〜20:00 の 30 分ごとの radio（name="cutoff_minute"）を縦のスクロールに並べ、
    まん中の緑の帯に止まった時刻を選ぶ（1 日の上限と同じ部品・.limit__*・public/js/app.js の cutoffPicker）。JS が無くても押せば選べる。
    上に選んでいる決まり（「前日 12:00」）を大きく出し、下に次のお弁当の日の締切（「あした 12/9（水）のお弁当は 12/8（火）12:00 まで」）を出す。
    どちらも選んだ値に合わせて Alpine で変える（JS が無ければ今の値の字）。次のお弁当の日が無ければ下の字は出さない。
    下の字の初めはその日の今の締切（行がある日は行の値・C-3）。その日に注文（PAID か PENDING）があるなど、保存しても締切が変わらない日（$untilFixed）は、選んでも変えない（C-4）。
    保存する（PUT /kitchen/shop/cutoff・PRG）とお店の画面へ戻り、「注文の締切」のカードに「保存しました」を出す。誤りのときはこの画面へ戻す（CutoffRequest）。
    初めの選択は今の決まり。断って戻ったときは、選べる値なら送った値（old）。
--}}
@extends('layouts.kitchen')

{{-- 長い行を折らない設定で 1 行に詰まるので外す --}}
{{-- blade-formatter-disable --}}
@php
    // 選べる値でない old（よその形で送られた値）は、今の決まりに戻す
    $sentDays = old('cutoff_days_before');
    $sentMinute = old('cutoff_minute');
    $days = is_string($sentDays) && in_array($sentDays, array_map(strval(...), array_keys($dayOptions)), true) ? (int) $sentDays : $rule->daysBefore;
    $minute = is_string($sentMinute) && in_array($sentMinute, array_map(strval(...), array_keys($timeOptions)), true) ? (int) $sentMinute : $rule->minute;
    $cutoffError = $errors->first('cutoff_days_before') ?: $errors->first('cutoff_minute');
@endphp
{{-- blade-formatter-enable --}}

@section('title', '締切を編集')
@section('heading', '締切を編集')
@section('crumbs')
    <x-crumbs :items="[['お店', route('kitchen.shop')]]" current="締切を編集" />
@endsection
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

@section('content')
    <x-action-form :action="route('kitchen.shop.cutoff.update')" submit="保存する" class="content">
        @method('PUT')
        <fieldset class="cutoff" x-data="cutoffPicker" x-on:change="changed" @if ($lead !== null) data-lead="{{ $lead }}" @endif @if ($cutoffError !== '') aria-describedby="f-cutoff-err" @endif>
            <legend class="label">締切</legend>
            <x-tip class="limit__tip" label="締切のこと">新しい注文は締切の 15 分前まで。変えた締切は、まだ注文の無い日から効きます</x-tip>
            <p class="limit__now"><span class="limit__value" x-text="readout">{{ $dayOptions[$days]['label'] }} {{ $timeOptions[$minute] }}</span></p>
            <div class="cutoff__days" role="radiogroup" aria-label="何日前">
                @foreach ($dayOptions as $value => $option)
                    <label class="limit__btn"><input class="sr" type="radio" name="cutoff_days_before" value="{{ $value }}" data-label="{{ $option['label'] }}" @if ($option['date'] !== null) data-date="{{ $option['date'] }}" @endif @checked($days === $value)>{{ $option['label'] }}</label>
                @endforeach
            </div>
            <div class="limit__frame">
                <div class="limit__wheel" x-ref="wheel" role="radiogroup" aria-label="締切の時刻">
                    <div class="limit__list">
                        @foreach ($timeOptions as $value => $label)
                            <label class="limit__opt"><input class="sr" type="radio" name="cutoff_minute" value="{{ $value }}" @checked($minute === $value)><span class="num">{{ $label }}</span></label>
                        @endforeach
                    </div>
                </div>
            </div>
            @if ($until !== null)
                <p class="cutoff__until" @if (!$untilFixed) x-text="until" @endif>{{ $until }}</p>
            @endif
            @if ($cutoffError !== '')
                <p class="error" id="f-cutoff-err">＊{{ $cutoffError }}</p>
            @endif
        </fieldset>
    </x-action-form>

    <x-button variant="outline" :href="route('kitchen.shop')">やめる</x-button>
@endsection
