{{--
    店の一覧（設計書 §13-2・admin-design K-1〜K-7）。表: 店名（詳細へのリンク・下線は hover とフォーカスだけ）・状態（公開／非公開／停止・KitchenDirectory::stateLabel）・現場。
    現場は QR が有効な現場の数（KitchenDirectory::activeSiteCounts）。数字だけ。新しい順に 20 件ずつ（<x-ops-pager>）。
    見出しの下に切り替え（partials/kitchen-tabs）。
    表の上に絞り込み（<x-ops-filter>・店名と住所は部分一致・状態・担当現場・条件は全部を満たす物）。決まりは KitchenDirectory::paginate と ListSearch。
    店が 1 つも無いときは絞り込みを出さず「まだありません」。条件に合う店が無いときは、絞り込みを残して「条件に合う店はありません」。
    取り決め・許可・保険の列・登録した日・店を作るボタンは置かない（店は弁当屋が自分で登録する）。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\KitchenDirectory')

@section('title', '店')
@section('heading', '店')

@section('content')
    @include('ops.partials.kitchen-tabs')

    @if (!$hasKitchens)
        <p class="lead">店はまだありません</p>
    @else
        <x-ops-filter :action="route('ops.kitchens.index')" :filtered="$filtered">
            <x-field name="name" label="店名" autocomplete="off" :value="$filters['name']" />
            <x-field name="address" label="住所" autocomplete="off" :value="$filters['address']" />
            <div class="field">
                <label class="label" for="f-status">状態</label>
                <select class="input" id="f-status" name="status">
                    <option value="" @selected($filters['status'] === '')>すべて</option>
                    <option value="public" @selected($filters['status'] === 'public')>公開</option>
                    <option value="private" @selected($filters['status'] === 'private')>非公開</option>
                    <option value="suspended" @selected($filters['status'] === 'suspended')>停止</option>
                </select>
            </div>
            <div class="field">
                <label class="label" for="f-site">担当現場</label>
                <select class="input" id="f-site" name="site">
                    <option value="" @selected($filters['site'] === '')>すべて</option>
                    <option value="none" @selected($filters['site'] === 'none')>なし</option>
                    @foreach ($siteOptions as $siteId => $siteName)
                        <option value="{{ $siteId }}" @selected($filters['site'] === (string) $siteId)>{{ $siteName }}</option>
                    @endforeach
                </select>
            </div>
        </x-ops-filter>
        @if ($kitchens->isEmpty())
            <p class="lead">条件に合う店はありません</p>
        @else
            <div class="ops-table-wrap">
                <table class="ops-table">
                    <thead>
                        <tr>
                            <th scope="col">店名</th>
                            <th class="ops-nowrap" scope="col">状態</th>
                            <th class="ops-nowrap" scope="col">現場</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($kitchens as $kitchen)
                            <tr>
                                <th scope="row"><a class="ops-row-link" href="{{ route('ops.kitchens.show', $kitchen) }}">{{ KitchenDirectory::displayName($kitchen) }}</a></th>
                                <td class="ops-nowrap">{{ KitchenDirectory::stateLabel($kitchen) }}</td>
                                <td class="ops-nowrap num">{{ $siteCounts[$kitchen->id] ?? 0 }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ops-pager :paginator="$kitchens" />
        @endif
    @endif
@endsection
