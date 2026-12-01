{{--
    表記（売り手の版の一覧・設計書 §13-2・§6-1 O-12・D-41）。
    今の版の中身は ⓘ に隠さず地の字で出す。版の一覧は新しい順（使い始める日・屋号・今の版の印）。
    知らせ（session の flash 'notice' の for が legal の物）は <x-action-form> の知らせと同じ形で出す。
--}}
@extends('layouts.ops')
@use('App\Domain\Time\JstDate')

@php
    $flash = session('notice');
    $notice = is_array($flash) && ($flash['for'] ?? null) === 'legal' && is_string($flash['text'] ?? null) ? $flash : null;
    $quiet = $notice !== null && ($notice['tone'] ?? 'ok') === 'quiet';
@endphp

@section('title', '表記')
@section('heading', '表記')
@section('back_url', route('ops.home'))
@section('back_label', 'ホーム')

@section('content')
    @if ($notice !== null)
        <div @class(['notice', 'notice--quiet' => $quiet]) role="status" tabindex="-1" x-data="flashNotice">
            @unless ($quiet)
                <svg class="ico ok" aria-hidden="true">
                    <use href="#i-check" />
                </svg>
            @endunless
            <span class="grow">{{ $notice['text'] }}</span>
        </div>
    @endif

    <x-button :href="route('ops.legal.create')" variant="outline"><svg class="ico ico--sm" aria-hidden="true">
            <use href="#i-plus" />
        </svg>版を足す</x-button>

    <section aria-labelledby="legal-current">
        <h2 class="section-label" id="legal-current">今の版</h2>
        @if ($current === null)
            <p class="lead">今の版はまだありません</p>
        @else
            <ul class="list">
                <li><span class="grow"><span class="meta">氏名（戸籍上）</span><span class="name">{{ $current->legal_name ?? 'なし' }}</span></span></li>
                <li><span class="grow"><span class="meta">屋号</span><span class="name">{{ $current->trade_name }}</span></span></li>
                <li><span class="grow"><span class="meta">運営統括責任者</span><span class="name">{{ $current->supervisor_name ?? 'なし' }}</span></span></li>
                <li><span class="grow"><span class="meta">住所と電話の出し方</span><span class="name">{{ $addressModes[$current->address_mode->value] }}</span></span></li>
                <li><span class="grow"><span class="meta">通知用の住所</span><span class="name">{{ $current->notice_address ?? 'なし' }}</span></span></li>
                <li><span class="grow"><span class="meta">通知用の電話</span><span class="name num">{{ $current->notice_phone ?? 'なし' }}</span></span></li>
                <li><span class="grow"><span class="meta">連絡先のメール</span><span class="name">{{ $current->email }}</span></span></li>
                <li><span class="grow"><span class="meta">登録番号</span><span class="name num">{{ $current->invoice_registration_no ?? 'なし' }}</span></span></li>
                <li><span class="grow"><span class="meta">使い始めた日</span><span class="name num">{{ JstDate::dateOf($current->valid_from) }}</span></span></li>
            </ul>
        @endif
    </section>

    <section aria-labelledby="legal-versions">
        <h2 class="section-label" id="legal-versions">版</h2>
        @if ($versions->isEmpty())
            <p class="lead">版はまだありません</p>
        @else
            <ul class="list">
                @foreach ($versions as $version)
                    <li data-seller-version="{{ $version->id }}">
                        <span class="grow">
                            <span class="name">{{ $version->trade_name }}</span>
                            <span class="meta"><span class="num">{{ JstDate::dateOf($version->valid_from) }}</span> から</span>
                        </span>
                        @if ($current !== null && $current->id === $version->id)
                            <span class="state state--done">今の版</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection
