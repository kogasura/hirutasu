{{--
    店の取り決め・営業許可・保険の記録と、写真の枠を直す（GET /ops/kitchens/{kitchen}/compliance・設計書 §6-1 O-21・D-39・Q-25）。
    5 つの欄はいつも任意（空にすると消す）。日付は JST の日付。写真の枠は 0〜500 枚で、今の写真の数より少なくできない。
--}}
@extends('layouts.ops')

@use('App\Domain\Time\JstDate')
@use('App\Http\Requests\Ops\KitchenComplianceRequest')
@use('Carbon\CarbonImmutable')
@use('App\Services\Ops\KitchenDirectory')

@php
    $shopName = KitchenDirectory::displayName($kitchen);
    $today = JstDate::dateOf(CarbonImmutable::now('UTC'));
@endphp

@section('title', '記録と写真の枠')
@section('heading', '記録と写真の枠')
@section('back_url', route('ops.kitchens.show', $kitchen))
@section('back_label', $shopName)

@section('content')
    <section aria-labelledby="compliance-records">
        <h2 class="section-label" id="compliance-records">取り決め・許可・保険</h2>
        <x-action-form :action="route('ops.kitchens.compliance.update', $kitchen)" submit="保存する" notice="kitchen-compliance" class="content">
            @method('PUT')
            <x-field name="agreement_version" label="取り決めの版" :maxlength="KitchenComplianceRequest::VERSION_MAX" autocomplete="off" :value="$kitchen->agreement_version" />
            <x-field name="agreement_signed_at" label="取り決めを結んだ日" type="date" :min="KitchenComplianceRequest::EARLIEST" :max="$today" class="num" :value="$kitchen->agreement_signed_at?->format('Y-m-d')" />
            <x-field name="permit_no" label="営業許可の番号" :maxlength="KitchenComplianceRequest::PERMIT_NO_MAX" autocomplete="off" :value="$kitchen->permit_no" />
            <x-field name="permit_expires_on" label="営業許可の期限" type="date" :min="KitchenComplianceRequest::EARLIEST" :max="KitchenComplianceRequest::LATEST" class="num" :value="$kitchen->permit_expires_on?->format('Y-m-d')" />
            <x-field name="insurance_confirmed_at" label="保険を確かめた日" type="date" :min="KitchenComplianceRequest::EARLIEST" :max="$today" class="num" :value="$kitchen->insurance_confirmed_at?->format('Y-m-d')" />
        </x-action-form>
    </section>

    <section aria-labelledby="compliance-image-quota">
        <h2 class="section-label" id="compliance-image-quota">写真の枠</h2>
        <ul class="list">
            <li><span class="grow"><span class="name">使っている写真</span><span class="meta"><span class="num">{{ $imageCount }}</span> 枚</span></span></li>
        </ul>
        <x-action-form :action="route('ops.kitchens.image_quota.update', $kitchen)" submit="枠を変える" variant="outline" notice="kitchen-image-quota" class="content">
            @method('PUT')
            <x-field name="image_quota" label="写真の枠（枚）" required inputmode="numeric" autocomplete="off" class="num" :value="$kitchen->image_quota" />
        </x-action-form>
    </section>
@endsection
