{{-- メニューの一覧（設計書 §6-2 K-5・Q-43・§13-2・見本 hirutasu-vendor.html の「メニューの一覧」と「空のとき」）。
     品目ごとに値段・出す／休み（<x-toggle-form>）・直すへの口。並びは並び順の小さい順。
     日替わりの枠（K-6）の品目には「日替わりの枠」の印を出す。
     「酒類は出せません」は取り決めに近い決まりなので、ⓘ に入れず地の字で出す（D-41）。 --}}
@extends('layouts.kitchen')

@section('title', 'メニュー')
@section('heading', 'メニュー')
@section('shopname', $shopName)

@section('content')
    <x-button variant="outline" :href="route('kitchen.daily')">日替わり</x-button>

    @if ($items->isEmpty())
        <p class="lead">まず、売る弁当を<br>1 つ足しましょう</p>
        <x-button :href="route('kitchen.menu.create')"><svg class="ico" aria-hidden="true">
                <use href="#i-plus" />
            </svg>弁当を足す</x-button>
    @else
        <div class="staterow">
            <p class="lead"><span class="num">{{ $items->count() }}</span>品</p>
            <x-button variant="outline" auto :href="route('kitchen.menu.create')"><svg class="ico ico--sm" aria-hidden="true">
                    <use href="#i-plus" />
                </svg>弁当を足す</x-button>
        </div>

        <ul class="list">
            @foreach ($items as $item)
                <li>
                    <div class="grow">
                        <span class="name">{{ $item->name }}</span>
                        @if ($item->is_daily)
                            <span class="meta" data-daily-slot>日替わりの枠</span>
                        @endif
                        <span class="meta"><span class="num">{{ number_format($item->unit_price) }}</span>円</span>
                        <x-toggle-form :action="route('kitchen.menu.rest', ['menuItem' => $item->id])" name="serve" :label="$item->name . 'を出す'" :checked="!$item->is_resting" :notice="'menu-item-' . $item->id" />
                    </div>
                    <x-button variant="text" :href="route('kitchen.menu.edit', ['menuItem' => $item->id])">直す<span class="sr">（{{ $item->name }}）</span></x-button>
                </li>
            @endforeach
        </ul>
    @endif

    <p class="lead">酒類は出せません</p>
@endsection
