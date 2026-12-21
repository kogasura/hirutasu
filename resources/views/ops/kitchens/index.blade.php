{{--
    店の一覧（設計書 §13-2・admin-design K-1〜K-6）。表: 店名（詳細へのリンク）・状態（公開／非公開／停止・KitchenDirectory::stateLabel）・現場。
    現場は QR が有効な現場の数（KitchenDirectory::activeSiteCounts）。数字だけ。新しい順に 50 件ずつ。
    取り決め・許可・保険の列・登録した日・店を作るボタンは置かない（店は弁当屋が自分で登録する）。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\KitchenDirectory')

@section('title', '店')
@section('heading', '店')

@section('content')
    {{-- 店が 1 つも無いときだけ「まだありません」。最後より先のページは空の表と前へのリンクだけ --}}
    @if ($kitchens->isEmpty() && $kitchens->onFirstPage())
        <p class="lead">店はまだありません</p>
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
                            <th scope="row"><a href="{{ route('ops.kitchens.show', $kitchen) }}">{{ KitchenDirectory::displayName($kitchen) }}</a></th>
                            <td class="ops-nowrap">{{ KitchenDirectory::stateLabel($kitchen) }}</td>
                            <td class="ops-nowrap num">{{ $siteCounts[$kitchen->id] ?? 0 }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($kitchens->hasPages())
            <nav aria-label="ページ" class="ops-actions">
                @if ($kitchens->previousPageUrl() !== null)
                    <x-button variant="text" :href="$kitchens->previousPageUrl()">前の {{ KitchenDirectory::PER_PAGE }} 件</x-button>
                @endif
                @if ($kitchens->nextPageUrl() !== null)
                    <x-button variant="text" :href="$kitchens->nextPageUrl()">次の {{ KitchenDirectory::PER_PAGE }} 件</x-button>
                @endif
            </nav>
        @endif
    @endif
@endsection
