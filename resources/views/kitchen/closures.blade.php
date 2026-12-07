{{-- 休業日の月表（設計書 §6-2 K-9・Q-04・§13-2）。
     日ごとに休業日の切り替え（<x-toggle-form>）・祝日の名前・営業しない曜日の印。
     今日より前の日は変えられないので、切り替えを出さず、休業日だったかの字だけを出す。
     祝日は自動では休業日にしない（H-11）。この先の祝日のうち、まだ休業日でない日がある月だけ、まとめて休業日にする口を出す。
     口が無い月（入れ終えた・古いタブから送った）は、まとめて入れた知らせを見出しの下に出す。
     祝日の表に無い年の月は、祝日がまだ入っていないことを ⓘ で出す。 --}}
@extends('layouts.kitchen')

@section('title', '休業日')
@section('heading', '休業日')
@section('shopname', $shopName)

@section('content')
    <div class="staterow">
        @if ($prevMonth !== null)
            <x-button variant="text" :href="route('kitchen.closures', ['month' => $prevMonth])">前の月</x-button>
        @endif
        <h2 class="lead">{{ $heading }}</h2>
        @if ($nextMonth !== null)
            <x-button variant="text" :href="route('kitchen.closures', ['month' => $nextMonth])">次の月</x-button>
        @endif
    </div>

    @unless ($holidaysKnown)
        <x-tip label="祝日のこと">この年の祝日はまだ入っていません</x-tip>
    @endunless

    @if ($canAddHolidays)
        <x-action-form :action="route('kitchen.closures.holidays')" submit="この月の祝日を休業日にする" variant="outline" notice="closure-holidays">
            <input type="hidden" name="month" value="{{ $month }}">
        </x-action-form>
    @elseif ($holidaysNotice !== null)
        {{-- 形は <x-action-form> の知らせと同じ --}}
        <div @class([
            'notice',
            'notice--quiet' => $holidaysNotice['tone'] === 'quiet',
            'notice--alert' => $holidaysNotice['tone'] === 'alert',
        ]) role="status" tabindex="-1" x-data="flashNotice" data-notice="closure-holidays">
            @if ($holidaysNotice['tone'] === 'ok')
                <svg class="ico ok" aria-hidden="true">
                    <use href="#i-check" />
                </svg>
            @endif
            <span class="grow">{{ $holidaysNotice['text'] }}</span>
        </div>
    @endif

    <ul class="list">
        @foreach ($days as $day)
            <li data-date="{{ $day['date'] }}">
                <div class="grow">
                    <span class="name">{{ $day['label'] }}</span>
                    @if ($day['holiday'] !== null)
                        <span class="meta">{{ $day['holiday'] }}</span>
                    @endif
                    @unless ($day['weeklyOpen'])
                        <span class="meta">営業しない曜日</span>
                    @endunless
                    @if ($day['past'])
                        @if ($day['exception'] && !$day['open'])
                            <span class="meta">休業日</span>
                        @endif
                    @else
                        <x-toggle-form :action="route('kitchen.closures.toggle')" name="closed" :label="$day['label'] . 'を休業日にする'" :checked="!$day['open']" on="休み" off="営業" :notice="'closure-' . $day['date']">
                            <input type="hidden" name="date" value="{{ $day['date'] }}">
                        </x-toggle-form>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
@endsection
