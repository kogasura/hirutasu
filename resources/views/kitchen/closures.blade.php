{{-- 休業日の月表（設計書 §6-2 K-9・Q-04・§13-2）。
     日ごとに休業日の切り替え（<x-toggle-form>）・祝日の名前・営業しない曜日の印。
     今日より前の日は変えられないので、切り替えを出さず、休業日だったかの字だけを出す。
     祝日は自動では休業日にしない（H-11）。この先の祝日がある月だけ、まとめて休業日にする口を出す。 --}}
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

    @if ($canAddHolidays)
        <x-action-form :action="route('kitchen.closures.holidays')" submit="この月の祝日を休業日にする" variant="outline" notice="closure-holidays">
            <input type="hidden" name="month" value="{{ $month }}">
        </x-action-form>
    @endif

    <ul class="list">
        @foreach ($days as $day)
            <li data-date="{{ $day['date'] }}">
                <div class="grow">
                    <span class="name">{{ $day['label'] }}</span>
                    @if ($day['holiday'] !== null)
                        <span class="meta">{{ $day['holiday'] }}</span>
                    @endif
                    @unless ($day['businessDay'])
                        <span class="meta">営業しない曜日</span>
                    @endunless
                    @if ($day['past'])
                        @if ($day['closed'])
                            <span class="meta">休業日</span>
                        @endif
                    @else
                        <x-toggle-form :action="route('kitchen.closures.toggle')" name="closed" :label="$day['label'].'を休業日にする'" :checked="$day['closed']" on="休み" off="営業" :notice="'closure-'.$day['date']">
                            <input type="hidden" name="date" value="{{ $day['date'] }}">
                        </x-toggle-form>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
@endsection
