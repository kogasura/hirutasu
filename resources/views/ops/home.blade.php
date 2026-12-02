{{-- 運営者のホーム（GET /ops・設計書 §13-2・D-41）。下のナビは置かず、行き先の一覧を並べる。いちばん下にログアウト（POST・CSRF）。 --}}
@extends('layouts.ops')

@section('title', '運営のホーム')
@section('heading', 'ホーム')

@section('content')
    <nav aria-label="行き先">
        <div class="list">
            @foreach ($links as $link)
                <a href="{{ $link['url'] }}"><span class="grow"><span class="name">{{ $link['label'] }}</span></span><svg class="ico" aria-hidden="true">
                        <use href="#i-chevron" />
                    </svg></a>
            @endforeach
        </div>
    </nav>

    <x-action-form :action="route('ops.logout')" submit="ログアウト" variant="outline" />
@endsection
