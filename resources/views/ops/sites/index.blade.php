{{--
    現場の一覧（設計書 §13-2・O-1・O-1b・O-5・admin-design S-1〜S-5）。表: 現場名（詳細へのリンク）・状態（稼働／停止）・担当店舗・住所（都道府県から）。
    担当店舗は QR が有効な店（SiteQrIssuer::activeKitchenNamesBySite・割り当てた順）。2 店から「先頭の店、ほか n 店」に縮め、無ければ「なし」。
    「現場を作る」は見出しの右（L-7）。検索・絞り込み・加算額の列は置かない（S-5）。
--}}
@extends('layouts.ops')
@use('App\Domain\Geo\Prefecture')

@section('title', '現場')
@section('heading', '現場')

@section('action')
    <x-button :href="route('ops.sites.create')">現場を作る</x-button>
@endsection

@section('content')
    @if ($sites->isEmpty())
        <p class="lead">現場はまだありません</p>
    @else
        <div class="ops-table-wrap">
            <table class="ops-table">
                <thead>
                    <tr>
                        <th scope="col">現場名</th>
                        <th class="ops-nowrap" scope="col">状態</th>
                        <th scope="col">担当店舗</th>
                        <th scope="col">住所</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($sites as $site)
                        @php
                            $names = $kitchenNames[$site->id] ?? [];
                            $shops = match (count($names)) {
                                0 => 'なし',
                                1 => $names[0],
                                default => $names[0] . '、ほか ' . (count($names) - 1) . ' 店',
                            };
                        @endphp
                        <tr>
                            <th scope="row"><a href="{{ route('ops.sites.show', $site) }}">{{ $site->name }}</a></th>
                            <td class="ops-nowrap">{{ $site->stopped_at !== null ? '停止' : '稼働' }}</td>
                            <td>{{ $shops }}</td>
                            <td>{{ Prefecture::name($site->prefecture) . $site->address }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
