{{-- 店の一覧（GET /ops/kitchens・設計書 §13-2）。新しい順に 50 件ずつ。 --}}
@extends('layouts.ops')

@use('App\Domain\Time\JstDate')
@use('App\Services\Ops\KitchenDirectory')

@section('title', '店の一覧')
@section('heading', '店')
@section('back_url', route('ops.home'))
@section('back_label', 'ホーム')

@section('content')
    {{-- 店が 1 つも無いときだけ「まだありません」。最後より先のページは空の一覧と前へのボタンだけ --}}
    @if ($kitchens->isEmpty() && $kitchens->onFirstPage())
        <p class="lead">店はまだありません</p>
    @else
        <div class="list">
            @foreach ($kitchens as $kitchen)
                <a href="{{ route('ops.kitchens.show', $kitchen) }}">
                    <span class="grow">
                        <span class="name">{{ KitchenDirectory::displayName($kitchen) }}</span>
                        <span class="meta"><span class="state {{ KitchenDirectory::statusClass($kitchen->status) }}">{{ KitchenDirectory::statusLabel($kitchen->status) }}</span></span>
                        <span class="meta">{{ KitchenDirectory::isPublished($kitchen) ? '公開中' : '公開していない' }}・<span class="num">{{ JstDate::dateOf($kitchen->created_at) }}</span> 登録</span>
                    </span>
                    <svg class="ico" aria-hidden="true">
                        <use href="#i-chevron" />
                    </svg>
                </a>
            @endforeach
        </div>
        @if ($kitchens->hasPages())
            <nav aria-label="ページ" class="staterow">
                @if ($kitchens->previousPageUrl() !== null)
                    <x-button variant="outline" auto :href="$kitchens->previousPageUrl()">前の {{ KitchenDirectory::PER_PAGE }} 件</x-button>
                @endif
                @if ($kitchens->nextPageUrl() !== null)
                    <x-button variant="outline" auto :href="$kitchens->nextPageUrl()">次の {{ KitchenDirectory::PER_PAGE }} 件</x-button>
                @endif
            </nav>
        @endif
    @endif
@endsection
