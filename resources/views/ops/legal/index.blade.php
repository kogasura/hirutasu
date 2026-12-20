{{--
    特商法の表記（売り手の版の一覧・設計書 §13-2・§6-1 O-12・admin-design A-2）。
    今の版の中身は ⓘ に隠さず、項目の一覧（dl）で出す。版の一覧は新しい順の表（屋号・使い始める日・状態の列に「今の版」の字）。
    版は足すだけ（直す・消すは無い）。「版を足す」を見出しの右に置く（L-7）。
    知らせ（session の flash 'notice' の for が legal の物）は <x-action-form> の知らせと同じ形で出す。
--}}
@extends('layouts.ops')
@use('App\Domain\Time\JstDate')

@php
    $flash = session('notice');
    $notice = is_array($flash) && ($flash['for'] ?? null) === 'legal' && is_string($flash['text'] ?? null) ? $flash : null;
    $quiet = $notice !== null && ($notice['tone'] ?? 'ok') === 'quiet';
@endphp

@section('title', '特商法の表記')
@section('heading', '特商法の表記')

@section('action')
    <x-button :href="route('ops.legal.create')">版を足す</x-button>
@endsection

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

    <section class="ops-sec" aria-labelledby="legal-current">
        <h2 class="section-label" id="legal-current">今の版</h2>
        @if ($current === null)
            <p class="lead">今の版はまだありません</p>
        @else
            <dl class="ops-dl">
                <div>
                    <dt>氏名（戸籍上）</dt>
                    <dd>{{ $current->legal_name ?? 'なし' }}</dd>
                </div>
                <div>
                    <dt>屋号</dt>
                    <dd>{{ $current->trade_name }}</dd>
                </div>
                <div>
                    <dt>運営統括責任者</dt>
                    <dd>{{ $current->supervisor_name ?? 'なし' }}</dd>
                </div>
                <div>
                    <dt>住所と電話の出し方</dt>
                    <dd>{{ $addressModes[$current->address_mode->value] }}</dd>
                </div>
                <div>
                    <dt>通知用の住所</dt>
                    <dd>{{ $current->notice_address ?? 'なし' }}</dd>
                </div>
                <div>
                    <dt>通知用の電話</dt>
                    <dd class="num">{{ $current->notice_phone ?? 'なし' }}</dd>
                </div>
                <div>
                    <dt>連絡先のメール</dt>
                    <dd>{{ $current->email }}</dd>
                </div>
                <div>
                    <dt>登録番号</dt>
                    <dd class="num">{{ $current->invoice_registration_no ?? 'なし' }}</dd>
                </div>
                <div>
                    <dt>使い始めた日</dt>
                    <dd class="num">{{ JstDate::dateOf($current->valid_from) }}</dd>
                </div>
            </dl>
        @endif
    </section>

    <section class="ops-sec" aria-labelledby="legal-versions">
        <h2 class="section-label" id="legal-versions">版の一覧</h2>
        @if ($versions->isEmpty())
            <p class="lead">版はまだありません</p>
        @else
            <div class="ops-table-wrap">
                <table class="ops-table">
                    <thead>
                        <tr>
                            <th scope="col">屋号</th>
                            <th scope="col">使い始める日</th>
                            <th scope="col">状態</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($versions as $version)
                            <tr data-seller-version="{{ $version->id }}">
                                <th scope="row">{{ $version->trade_name }}</th>
                                <td class="num">{{ JstDate::dateOf($version->valid_from) }}</td>
                                <td>
                                    @if ($current !== null && $current->id === $version->id)
                                        今の版
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
