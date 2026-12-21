{{--
    店を現場に紐づける（admin-design QR-3・見本 LinkSite）。店の詳細の見出しの右の「現場に紐づける」から開く。
    選べるのは、稼働している現場で、この店の有効な QR がまだ無いもの（SiteQrIssuer::assignableSites）。$sites は公開でない店では null。
    出すと札の画面（ops.sites.qrs.card）へ。断ったらこの画面へ戻して理由を出す。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\KitchenDirectory')

@php
    $shopName = KitchenDirectory::displayName($kitchen);
@endphp

@section('title', $shopName . 'を現場に紐づける')
@section('heading', $shopName . 'を現場に紐づける')
@section('back_url', route('ops.kitchens.show', $kitchen))
@section('back_label', $shopName)

@section('content')
    @if ($sites === null)
        <p class="lead">公開でない店には QR を出せません</p>
    @elseif ($sites->isEmpty())
        <p class="lead">紐づけられる稼働中の現場がありません</p>
    @else
        @include('ops.partials.qr-choices', [
            'action' => route('ops.kitchens.qrs.store', $kitchen),
            'name' => 'site_id',
            'legend' => '現場',
            'choices' => $sites->mapWithKeys(fn($site) => [$site->id => $site->name])->all(),
            'cancelUrl' => route('ops.kitchens.show', $kitchen),
        ])
    @endif
@endsection
