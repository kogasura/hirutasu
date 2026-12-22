{{--
    現場の一覧（設計書 §13-2・O-1・O-1b・O-5・admin-design S-1〜S-8）。表: 現場名（詳細へのリンク・下線は hover とフォーカスだけ）・状態（稼働／停止）・担当店舗・住所（都道府県から）。
    担当店舗は QR が有効な店（SiteQrIssuer::activeKitchenNamesBySite・割り当てた順）。2 店から「先頭の店、ほか n 店」に縮め、無ければ「なし」。
    「新規作成」（現場を作る画面へ）は、絞り込みの下・表のすぐ上の右（S-9・D-90・見出しの右には置かない）。加算額の列は置かない（S-5）。
    表の上に絞り込み（<x-ops-filter>・現場名と住所は部分一致・状態・担当店舗・条件は全部を満たす物）。表の下にページ送り（<x-ops-pager>・20 件ずつ）。
    決まりは SiteController::index と ListSearch。現場が 1 つも無いときは絞り込みを出さず「まだありません」。
    条件に合う現場が無いときは、絞り込みを残して「条件に合う現場はありません」。
--}}
@extends('layouts.ops')
@use('App\Domain\Geo\Prefecture')

@section('title', '現場')
@section('heading', '現場')

@section('content')
    @if (!$hasSites)
        <div class="ops-sec">
            <div class="ops-toolbar">
                <x-button :href="route('ops.sites.create')">新規作成</x-button>
            </div>
            <p class="lead">現場はまだありません</p>
        </div>
    @else
        <x-ops-filter :action="route('ops.sites.index')" :filtered="$filtered">
            <x-field name="name" label="現場名" autocomplete="off" :value="$filters['name']" />
            <x-field name="address" label="住所" autocomplete="off" :value="$filters['address']" />
            <div class="field">
                <label class="label" for="f-status">状態</label>
                <select class="input" id="f-status" name="status">
                    <option value="" @selected($filters['status'] === '')>すべて</option>
                    <option value="active" @selected($filters['status'] === 'active')>稼働</option>
                    <option value="stopped" @selected($filters['status'] === 'stopped')>停止</option>
                </select>
            </div>
            <div class="field">
                <label class="label" for="f-kitchen">担当店舗</label>
                <select class="input" id="f-kitchen" name="kitchen">
                    <option value="" @selected($filters['kitchen'] === '')>すべて</option>
                    <option value="none" @selected($filters['kitchen'] === 'none')>なし</option>
                    @foreach ($kitchenOptions as $kitchenId => $kitchenName)
                        <option value="{{ $kitchenId }}" @selected($filters['kitchen'] === (string) $kitchenId)>{{ $kitchenName }}</option>
                    @endforeach
                </select>
            </div>
        </x-ops-filter>
        <div class="ops-sec">
            <div class="ops-toolbar">
                <x-button :href="route('ops.sites.create')">新規作成</x-button>
            </div>
            @if ($sites->isEmpty())
                <p class="lead">条件に合う現場はありません</p>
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
                                    <th scope="row"><a class="ops-row-link" href="{{ route('ops.sites.show', $site) }}">{{ $site->name }}</a></th>
                                    <td class="ops-nowrap">{{ $site->stopped_at !== null ? '停止' : '稼働' }}</td>
                                    <td>{{ $shops }}</td>
                                    <td>{{ Prefecture::name($site->prefecture) . $site->address }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-ops-pager :paginator="$sites" />
            @endif
        </div>
    @endif
@endsection
