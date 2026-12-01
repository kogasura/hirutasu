{{--
    現場の一覧（設計書 §13-2・O-1・O-1b・O-5）。現場名・都道府県・止めているか・加算額。行を押すと詳細へ。
--}}
@extends('layouts.ops')
@use('App\Domain\Geo\Prefecture')

@section('title', '現場')
@section('heading', '現場')

@section('content')
    <x-button :href="route('ops.sites.create')" variant="outline"><svg class="ico ico--sm" aria-hidden="true">
            <use href="#i-plus" />
        </svg>現場を作る</x-button>

    @if ($sites->isEmpty())
        <p class="lead">現場はまだありません</p>
    @else
        <div class="list">
            @foreach ($sites as $site)
                <a href="{{ route('ops.sites.show', $site) }}">
                    <span class="grow">
                        <span class="name">{{ $site->name }}</span>
                        <span class="meta">{{ Prefecture::name($site->prefecture) }}・加算額 <span class="num">{{ number_format($site->markup) }}</span> 円</span>
                        @if ($site->stopped_at !== null)
                            <span class="state state--alert">止めています</span>
                        @endif
                    </span>
                    <svg class="ico" aria-hidden="true">
                        <use href="#i-chevron" />
                    </svg>
                </a>
            @endforeach
        </div>
    @endif
@endsection
