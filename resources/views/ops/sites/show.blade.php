{{--
    現場の詳細（設計書 §13-2・O-1・O-1b・O-5・D-90・admin-design S-10〜S-19・S-23）。上から 知らせ・「担当店舗」（partials/qrs・店ごとの枠に QR）・「現場の情報」・現場を止める／再開する。
    現場の情報は枠の中の項目の一覧（dl）: 状態（稼働／停止）・住所（都道府県から）・備考・加算額。見出しの横に「直す」（枠のあるボタン）。
    止める／再開するは、いちばん下の枠のあるボタン（確かめのダイアログ・<x-confirm-dialog>）。緑のボタンは見出しの右の「店を紐づける」（ops.sites.qrs.create）だけにする（§7・S-15）。
    担当店舗（有効な QR の店）が 1 つでもあれば「店を紐づける」を出さない（1 現場に 1 店の前提・D-91）。
    止めた現場と、紐づけられる公開の店が無いときも「店を紐づける」を出さず、担当店舗に理由（$linkBlocked）を書く（S-15）。
    知らせ（notice の site）は、いちばん上に出す。作った・直した・止めた・再開した・QR を止めた・出し直せなかった後の知らせ（読み込むとそこへフォーカスが移る）。
    QR と注文の URL を載せるので、返事は残させない（no-store・SiteController::show）。
--}}
@extends('layouts.ops')
@use('App\Domain\Geo\Prefecture')
@inject('siteQrs', 'App\Services\Ops\SiteQrIssuer')

@php
    // 担当店舗は 1 現場に 1 店の前提（D-91）。有効な QR の店が 1 つでもあれば「店を紐づける」を出さない（理由も書かない）
    $linked = $qrs->contains(fn($qr) => $qr->token_hash !== null);
    $linkBlocked = match (true) {
        $linked => null,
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
    @if (!$linked && $linkBlocked === null)
        <x-button :href="route('ops.sites.qrs.create', $site)">店を紐づける</x-button>
    @endif
@endsection

@section('content')
    <x-notice for="site" />

    @include('ops.sites.partials.qrs')

    <section class="ops-sec" aria-labelledby="site-info">
        <div class="ops-sec__head">
            <h2 class="section-label" id="site-info">現場の情報</h2>
            <div class="ops-actions ops-actions--boxed">
                <x-button :href="route('ops.sites.edit', $site)" variant="outline">直す</x-button>
            </div>
        </div>
        <dl class="ops-dl ops-panel">
            <div>
                <dt>状態</dt>
                <dd>{{ $site->stopped_at !== null ? '停止' : '稼働' }}</dd>
            </div>
            <div>
                <dt>住所</dt>
                <dd>{{ Prefecture::name($site->prefecture) . $site->address }}</dd>
            </div>
            <div>
                <dt>備考</dt>
                <dd>{{ $site->delivery_note ?? 'なし' }}</dd>
            </div>
            <div>
                <dt>加算額</dt>
                <dd>1 食 <span class="num">{{ number_format($site->markup) }}</span> 円</dd>
            </div>
        </dl>
    </section>

    <div class="ops-actions ops-actions--boxed">
        @if ($site->stopped_at !== null)
            <x-confirm-dialog :action="route('ops.sites.resume', $site)" name="site-resume" label="現場を再開する" title="現場を再開しますか" :target="$site->name" message="再開すると、この現場でまた注文を受けられます。" />
        @else
            <x-confirm-dialog :action="route('ops.sites.stop', $site)" name="site-stop" label="現場を止める" title="現場を止めますか" :target="$site->name" message="止めると、この現場の QR から注文できなくなります。" />
        @endif
    </div>
@endsection
