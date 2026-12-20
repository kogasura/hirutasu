{{--
    現場の詳細（設計書 §13-2・O-1・O-1b・O-5・admin-design S-10〜S-19）。上から「担当店舗」（partials/qrs）・「現場の情報」・現場を止める／再開する。
    現場の情報は項目の一覧（dl）: 状態（稼働／停止）・住所（都道府県から）・配達の申し送り・加算額。見出しの横に「直す」。
    止める／再開するは、いちばん下の字のボタン（2 回押す）。緑のボタンは見出しの右の「店を紐づける」（ops.sites.qrs.create）だけにする（§7・S-15）。
    止めた現場と、紐づけられる公開の店が無いときは「店を紐づける」を出さず、担当店舗に理由（$linkBlocked）を書く（S-15）。
    知らせ（notice の site）は、止める／再開するのボタンの下に出す。作った・直した・QR を止めた・出し直せなかった後の知らせも同じ所（読み込むとそこへフォーカスが移る）。
--}}
@extends('layouts.ops')
@use('App\Domain\Geo\Prefecture')
@inject('siteQrs', 'App\Services\Ops\SiteQrIssuer')

@php
    $linkBlocked = match (true) {
        $site->stopped_at !== null => '止めた現場には QR を出せません',
        $siteQrs->assignableKitchens($site)->isEmpty() => '紐づけられる公開の店がありません',
        default => null,
    };
@endphp

@section('title', $site->name)
@section('heading', $site->name)
@section('back_url', route('ops.sites.index'))
@section('back_label', '現場の一覧')

@section('action')
    @if ($linkBlocked === null)
        <x-button :href="route('ops.sites.qrs.create', $site)">店を紐づける</x-button>
    @endif
@endsection

@section('content')
    @include('ops.sites.partials.qrs')

    <section class="ops-sec" aria-labelledby="site-info">
        <div class="ops-sec__head">
            <h2 class="section-label" id="site-info">現場の情報</h2>
            <x-button :href="route('ops.sites.edit', $site)" variant="text">直す</x-button>
        </div>
        <dl class="ops-dl">
            <div>
                <dt>状態</dt>
                <dd>{{ $site->stopped_at !== null ? '停止' : '稼働' }}</dd>
            </div>
            <div>
                <dt>住所</dt>
                <dd>{{ Prefecture::name($site->prefecture) . $site->address }}</dd>
            </div>
            <div>
                <dt>配達の申し送り</dt>
                <dd>{{ $site->delivery_note ?? 'なし' }}</dd>
            </div>
            <div>
                <dt>加算額</dt>
                <dd>1 食 <span class="num">{{ number_format($site->markup) }}</span> 円</dd>
            </div>
        </dl>
    </section>

    <div class="ops-actions">
        @if ($site->stopped_at !== null)
            <x-confirm-twice :action="route('ops.sites.resume', $site)" label="現場を再開する" confirm="もう一度押すと再開します" variant="text" notice="site" />
        @else
            <x-confirm-twice :action="route('ops.sites.stop', $site)" label="現場を止める" confirm="もう一度押すと止めます" variant="text" notice="site" />
        @endif
    </div>
@endsection
