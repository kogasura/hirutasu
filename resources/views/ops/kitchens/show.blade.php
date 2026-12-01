{{--
    店の詳細（GET /ops/kitchens/{kitchen}・設計書 §13-2）。
    オーナーの連絡先（O-16）は POST の返事の画面にだけ出す（$contact）。GET では出さない。
--}}
@extends('layouts.ops')

@use('App\Domain\Geo\Prefecture')
@use('App\Domain\Time\JstDate')
@use('App\Services\Ops\KitchenDirectory')

@php
    $shopName = KitchenDirectory::displayName($kitchen);
    $address = ($kitchen->prefecture !== null ? Prefecture::name($kitchen->prefecture) : '') . ($kitchen->address ?? '');
@endphp

@section('title', $shopName)
@section('heading', $shopName)
@section('back_url', route('ops.kitchens.index'))
@section('back_label', '店の一覧')

@section('content')
    <div class="staterow">
        <span class="state {{ KitchenDirectory::statusClass($kitchen->status) }}">{{ KitchenDirectory::statusLabel($kitchen->status) }}</span>
        <span>{{ KitchenDirectory::isPublished($kitchen) ? '公開中' : '公開していない' }}</span>
    </div>

    <section aria-labelledby="kitchen-info">
        <h2 class="section-label" id="kitchen-info">お店の情報</h2>
        <ul class="list">
            <li><span class="grow"><span class="name">登録した日</span><span class="meta num">{{ JstDate::dateOf($kitchen->created_at) }}</span></span></li>
            <li><span class="grow"><span class="name">発注の知らせの宛先</span><span class="meta">{{ $kitchen->notify_email }}</span></span></li>
            <li><span class="grow"><span class="name">電話</span><span class="meta num">{{ $kitchen->phone ?? 'なし' }}</span></span></li>
            <li><span class="grow"><span class="name">住所</span><span class="meta">{{ $address !== '' ? $address : 'なし' }}</span></span></li>
        </ul>
    </section>

    <section aria-labelledby="kitchen-records">
        <h2 class="section-label" id="kitchen-records">取り決め・許可・保険</h2>
        <ul class="list">
            @foreach (KitchenDirectory::records($kitchen) as $label => $present)
                <li><span class="grow"><span class="name">{{ $label }}</span></span><span @class([
                    'state',
                    'state--done' => $present,
                    'state--open' => !$present,
                ])>{{ $present ? 'あり' : 'なし' }}</span></li>
            @endforeach
        </ul>
    </section>
    @include('ops.kitchens.partials.compliance')

    <section aria-labelledby="kitchen-owner">
        <h2 class="section-label" id="kitchen-owner">オーナーの連絡先</h2>
        @if ($contact === null)
            <x-action-form :action="route('ops.kitchens.owner_contact', $kitchen)" submit="オーナーの連絡先を見る" variant="outline" />
        @else
            <ul class="list">
                <li><span class="grow"><span class="name">氏名</span><span class="meta">{{ $contact['name'] ?? 'なし' }}</span></span></li>
                <li><span class="grow"><span class="name">電話</span><span class="meta num">{{ $contact['phone'] ?? 'なし' }}</span></span></li>
            </ul>
        @endif
    </section>
    @include('ops.kitchens.partials.control')
@endsection
