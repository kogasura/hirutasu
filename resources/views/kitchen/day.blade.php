{{-- 1 日の画面（設計書 §6-2 K-9・§13-2・D-63）。お店の画面のカレンダーの日から開く。
     見出しはその日、祝日なら名前、毎週の決まり（営業／休み）。切り替え 1 つ（営業する・<x-toggle-form>）で、その日だけ営業にするか休むかを決める。
     切り替えるとすぐ送り、この画面に戻って知らせと「取り消す」を出す（PRG）。
     PAID か PENDING の注文があるお弁当の日は休めないので、切り替えの代わりに「注文があるので休めません」を出す（D-45）。
     画面を開いた後に注文が入ってから送ったときは、断る知らせを出す。
     頭の道は「お店 › その日」（D-117）。「お店」はその日の月のカレンダーへ戻る。 --}}
@extends('layouts.kitchen')

@section('title', $day['label'])
@section('heading', $day['label'])
@section('crumbs')
    <x-crumbs :items="[['お店', route('kitchen.shop', ['month' => $month])]]" :current="$day['label']" />
@endsection
@if ($shopName !== null)
    @section('shopname', $shopName)
@endif

{{-- 注文のあるお弁当の日は休めない（D-45）。切り替えを出さない --}}
@php($locked = $day['open'] && $day['hasOrders'])

@section('content')
    <ul class="list">
        @if ($day['holiday'] !== null)
            <li><span class="grow name">{{ $day['holiday'] }}</span></li>
        @endif
        <li><span class="grow name">毎週の決まり</span><span class="name">{{ $day['weeklyOpen'] ? '営業' : '休み' }}</span></li>
        @if ($locked)
            <li><span class="grow name">この日</span><span class="name">営業</span></li>
        @endif
    </ul>

    @if ($locked)
        <p class="lead" data-no-toggle>注文があるので休めません</p>
    @else
        <x-toggle-form :action="route('kitchen.shop.day.update', ['date' => $day['date']])" name="open" :label="$day['label'] . 'に営業する'" :checked="$day['open']" on="営業" off="休み" />
    @endif
@endsection
