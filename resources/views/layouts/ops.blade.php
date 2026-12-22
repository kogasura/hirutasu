{{--
    運営者（ops）のログインした後の画面の骨（PC・admin-design §4-1・§7）。左にサイドメニュー、右に中身。
    狭い幅では専用の形を作らず、サイドメニューが上に折り返す（横にはみ出さない）。見た目は public/css/ops.css（この骨でだけ読む）。
    @section('title')・@section('heading') の見出し（h1）・@section('content') の中身。
    @section('action'): 見出しの右に置く、その画面でいちばん大事な操作 1 つ（L-7・無くてよい）。
    @section('back_url') と @section('back_label'): 詳細・入力の画面で、見出しの上に「（back_label）へ戻る」のリンクを出す（L-6）。

    サイドメニュー（L-2）: 現場・店 ／ ユーザー管理・特商法の表記・決済の準備 ／ ログアウト（POST・CSRF）。まとまりの見出しは付けない。
    ユーザー管理は運営者のアカウント（ops.operators.*）とお店のアカウント（ops.kitchen_accounts.*）の 2 つの画面の項目。
    今いる所（L-3）は route の名前の頭で決め、aria-current="page" を付ける。詳細・入力の画面は元の一覧の項目になる。
    どの頭にも当たらない画面（注文の領収書 ops.orders.receipt）は、どれも選ばない。
    ログインの前の画面は layouts.ops-entry（サイドメニューを出さない・L-8）。
--}}
@extends('layouts.app')

@use('App\Support\Assets')

{{-- 長い行を折らない設定で 1 行に詰まるので外す --}}
{{-- blade-formatter-disable --}}
@php
    // 行き先（route の名前・今いる所を決める route の名前の頭（1 つか複数）・字）。まとまりごとに間を空ける
    $opsMenu = [
        [
            ['route' => 'ops.sites.index', 'current' => 'ops.sites.*', 'label' => '現場'],
            ['route' => 'ops.kitchens.index', 'current' => 'ops.kitchens.*', 'label' => '店'],
        ],
        [
            ['route' => 'ops.operators.index', 'current' => ['ops.operators.*', 'ops.kitchen_accounts.*'], 'label' => 'ユーザー管理'],
            ['route' => 'ops.legal.index', 'current' => 'ops.legal.*', 'label' => '特商法の表記'],
            ['route' => 'ops.payments.index', 'current' => 'ops.payments.*', 'label' => '決済の準備'],
        ],
    ];
@endphp
{{-- blade-formatter-enable --}}

@section('frame', 'ops-shell')

@section('styles')
    <link rel="stylesheet" href="{{ Assets::url('css/ops.css') }}">
@endsection

@section('body')
    <nav class="ops-side" aria-label="メニュー">
        <img class="ops-side__logo" src="{{ Assets::url('images/logo-compact.svg') }}" alt="昼タス" width="98" height="32">
        @foreach ($opsMenu as $group)
            <ul class="ops-side__group">
                @foreach ($group as $item)
                    <li><a class="ops-side__link" href="{{ route($item['route']) }}" @if (request()->routeIs($item['current'])) aria-current="page" @endif>{{ $item['label'] }}</a></li>
                @endforeach
            </ul>
        @endforeach
        <form class="ops-side__group" method="POST" action="{{ route('ops.logout') }}">
            @csrf
            <button class="ops-side__link" type="submit">ログアウト</button>
        </form>
    </nav>
    <main class="ops-main">
        <header class="ops-head">
            @hasSection('back_url')
                <a class="ops-back" href="@yield('back_url')">@yield('back_label')へ戻る</a>
            @endif
            <div class="ops-head__row">
                <h1>@yield('heading')</h1>
                @yield('action')
            </div>
        </header>
        @yield('content')
    </main>
@endsection
