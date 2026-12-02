{{-- 弁当を足す・弁当を直す（設計書 §6-2 K-5・§13-2・見本 hirutasu-vendor.html の「弁当を直す」）。
     $item が null なら足す（POST）、あれば直す（PUT）と消す（DELETE・2 回押す・soft delete）。
     直すときは、写真の画面（K-7・kitchen.menu.photo）への口も出す。
     「日替わりの枠にする」（K-6）は hidden の 0 と checkbox の 1 で必ず送る。枠の品名は枠の名前（例: 日替わり A）で、
     日ごとの品名は日替わりの月表で入れる。先の日の品名が入った枠は外せない（断りの文をこの欄の下に出す）。 --}}
@extends('layouts.kitchen')

@php
    $heading = $item === null ? '弁当を足す' : '弁当を直す';
    $taxError = $errors->first('tax_category');
    $tax = old('tax_category', $item?->tax_category->value ?? \App\Domain\Menu\TaxCategory::Reduced->value);
    $dailyError = $errors->first('is_daily');
    $daily = old('is_daily', $item?->is_daily ? '1' : '0') === '1';
@endphp

@section('title', $heading)
@section('heading', $heading)
@section('back_url', route('kitchen.menu'))
@section('back_label', 'メニュー')

@section('content')
    <x-action-form :action="$item === null ? route('kitchen.menu.store') : route('kitchen.menu.update', ['menuItem' => $item->id])" submit="保存する" class="content">
        @if ($item !== null)
            @method('PUT')
        @endif
        <x-field name="name" label="品名" :value="$item?->name" required autocomplete="off" />
        <x-field name="unit_price" label="値段（円・税込）" :value="$item?->unit_price" required inputmode="numeric" autocomplete="off" />
        <div class="field">
            <label class="label" for="f-tax_category">税の区分<span class="req">必須</span></label>
            <select class="input" id="f-tax_category" name="tax_category" required @if ($taxError !== '') aria-invalid="true" aria-describedby="f-tax_category-err" @endif>
                <option value="{{ \App\Domain\Menu\TaxCategory::Reduced->value }}" @selected($tax === \App\Domain\Menu\TaxCategory::Reduced->value)>飲食料品</option>
                <option value="{{ \App\Domain\Menu\TaxCategory::Standard->value }}" @selected($tax === \App\Domain\Menu\TaxCategory::Standard->value)>飲食料品でないもの</option>
            </select>
            @if ($taxError !== '')
                <p class="error" id="f-tax_category-err">＊{{ $taxError }}</p>
            @endif
            <p class="lead">酒類は出せません</p>
        </div>
        <x-field name="sort_order" label="並び順" :value="$item?->sort_order ?? 0" inputmode="numeric" autocomplete="off" />
        <div class="field">
            <div class="staterow">
                <input type="hidden" name="is_daily" value="0">
                <label class="toggle">
                    <input type="checkbox" id="f-is_daily" name="is_daily" value="1" @checked($daily) @if ($dailyError !== '') aria-invalid="true" aria-describedby="f-is_daily-err" @endif>
                    <span class="track" aria-hidden="true"></span>
                    <span>日替わりの枠にする</span>
                </label>
                <x-tip label="日替わりの枠のこと">品名は枠の名前（例: 日替わり A）、値段は枠の値段にします。日ごとの品名は日替わりで入れます。</x-tip>
            </div>
            @if ($dailyError !== '')
                <p class="error" id="f-is_daily-err">＊{{ $dailyError }}</p>
            @endif
        </div>
    </x-action-form>

    @if ($item !== null)
        <x-button variant="outline" :href="route('kitchen.menu.photo', ['menuItem' => $item->id])"><svg class="ico ico--sm" aria-hidden="true">
                <use href="#i-camera" />
            </svg>写真</x-button>
        <x-confirm-twice :action="route('kitchen.menu.destroy', ['menuItem' => $item->id])" label="この弁当を消す" confirm="もう一度押すと消します" variant="outline">
            @method('DELETE')
        </x-confirm-twice>
    @endif
@endsection
