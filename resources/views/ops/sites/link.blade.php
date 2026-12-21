{{--
    現場に店を紐づける（admin-design QR-1・QR-2・見本 Link）。現場の詳細の見出しの右の「店を紐づける」から開く。
    選べるのは、公開の店で、この現場に有効な QR がまだ無いもの（SiteQrIssuer::assignableKitchens）。$kitchens は止めた現場では null。
    出すと札の画面（ops.sites.qrs.card）へ。断ったらこの画面へ戻して理由を出す。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\KitchenDirectory')

@section('title', $site->name . 'に店を紐づける')
@section('heading', $site->name . 'に店を紐づける')
@section('back_url', route('ops.sites.show', $site))
@section('back_label', $site->name)

@section('content')
    @if ($kitchens === null)
        <p class="lead">止めた現場には QR を出せません</p>
    @elseif ($kitchens->isEmpty())
        <p class="lead">紐づけられる公開の店がありません</p>
    @else
        @include('ops.partials.qr-choices', [
            'action' => route('ops.sites.qrs.issue', $site),
            'name' => 'kitchen_id',
            'legend' => '店',
            'choices' => $kitchens->mapWithKeys(fn($kitchen) => [$kitchen->id => KitchenDirectory::displayName($kitchen)])->all(),
            'cancelUrl' => route('ops.sites.show', $site),
        ])
    @endif
@endsection
