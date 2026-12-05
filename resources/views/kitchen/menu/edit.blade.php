{{-- 弁当を足す・弁当を直す（設計書 §6-2 K-5・§13-2・見本 hirutasu-vendor.html の「弁当を直す」）。
     $item が null なら足す（POST）、あれば直す（PUT）と消す（DELETE・2 回押す・soft delete）。
     直すときは、いちばん上に写真（無ければ「写真を入れる」の枠）を出し、押すと写真の画面（K-7）。
     消す口は押しまちがえないように、いちばん下の「ほかの操作」を開いたときだけ出す（ユーザーの決定 2026-12-05）。
     値段は配送料を含めた税込の値段を入れる（ⓘ で伝える・ユーザーの決定 2026-12-05）。税の区分にも ⓘ（お弁当は飲食料品）を付ける。 --}}
@extends('layouts.kitchen')

@php
    $heading = $item === null ? '弁当を足す' : '弁当を直す';
    $taxError = $errors->first('tax_category');
    $tax = old('tax_category', $item?->tax_category->value ?? \App\Domain\Menu\TaxCategory::Reduced->value);
@endphp

@section('title', $heading)
@section('heading', $heading)
@section('back_url', route('kitchen.menu'))
@section('back_label', 'メニュー')

@section('content')
    @if ($item !== null)
        <a class="menu-pic menu-pic--lg" href="{{ route('kitchen.menu.photo', ['menuItem' => $item->id]) }}">
            @if ($photoUrl !== null)
                <img class="photo photo--lg" src="{{ $photoUrl }}" alt="{{ $item->name }}の写真（押すと替えられます）">
            @else
                <span class="photo photo--lg menu-pic__empty"><svg class="ico" aria-hidden="true">
                        <use href="#i-camera" />
                    </svg>写真を入れる</span>
            @endif
        </a>
    @endif

    <x-action-form :action="$item === null ? route('kitchen.menu.store') : route('kitchen.menu.update', ['menuItem' => $item->id])" submit="保存する" class="content">
        @if ($item !== null)
            @method('PUT')
        @endif
        <x-field name="name" label="品名" :value="$item?->name" required autocomplete="off" />
        <x-field name="unit_price" label="値段（円・税込）" :value="$item?->unit_price" required inputmode="numeric" autocomplete="off" tip="配送料を含めた値段（税込）を入れてください" tip-label="値段のこと" />
        <div class="field field--tip">
            {{-- blade-formatter-disable-next-line --}}
            <label class="label" for="f-tax_category">税の区分<span class="req">必須</span></label>
            <x-tip class="tip--inline" label="税の区分のこと">お弁当・おかず・お茶は「飲食料品」（税 8%）です。ふつうはこのままで大丈夫です</x-tip>
            <select class="input" id="f-tax_category" name="tax_category" required @if ($taxError !== '') aria-invalid="true" aria-describedby="f-tax_category-err" @endif>
                <option value="{{ \App\Domain\Menu\TaxCategory::Reduced->value }}" @selected($tax === \App\Domain\Menu\TaxCategory::Reduced->value)>飲食料品</option>
                <option value="{{ \App\Domain\Menu\TaxCategory::Standard->value }}" @selected($tax === \App\Domain\Menu\TaxCategory::Standard->value)>飲食料品でないもの</option>
            </select>
            @if ($taxError !== '')
                <p class="error" id="f-tax_category-err">＊{{ $taxError }}</p>
            @endif
        </div>
        <x-field name="sort_order" label="並び順" :value="$item?->sort_order ?? 0" inputmode="numeric" autocomplete="off" />
    </x-action-form>

    @if ($item !== null)
        <details class="menu-more">
            <summary>ほかの操作<svg class="ico ico--sm" aria-hidden="true">
                    <use href="#i-chevron" />
                </svg></summary>
            <x-confirm-twice :action="route('kitchen.menu.destroy', ['menuItem' => $item->id])" label="この弁当を消す" confirm="もう一度押すと消します" variant="outline">
                @method('DELETE')
            </x-confirm-twice>
        </details>
    @endif
@endsection
