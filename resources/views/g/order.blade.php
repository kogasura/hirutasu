{{--
  注文者の完了画面（G-02・/g/order/<完了画面のトークン>・設計書 §13-2・§6-3 G-4・見本 ref/guest-mockup の o1〜o7）。
  状態の部分（M3 の計画 PR-10a）: 確認中（o1・o2）・支払い済み（o3 の受取番号と中身）・試験の注文（o4・計画 A-7）・時間切れ（o5）・
  受け付けられなかった支払い（o6・受取番号の無い CANCELED）。
  承諾の通知と領収書（PR-10b）: g/partials の 2 つの部品を置く。出すかは GuestOrderView が決め、出さないときは $notice・$receipt が null。
  承諾の通知は受取番号のある注文（取り消した後も残す・c4）、領収書は PAID だけ。試験の注文はどちらも出さない（§9-10・A-7）。
  時間切れ（o5）と受け付けられなかった支払い（o6）に「メニューへ戻る」は置かない（注文は QR のトークンをハッシュでしか持たず、
  メニューの URL を組めない・ユーザーの決定 2026-11-30）。
  印刷（o7・G-4 の (5)）: public/css/print.css を本文の中の link で読み（QR の札と同じ読み方・layouts は変えない）、
  印刷では g-noprint の物（下のリンク）を消す。印刷のボタンは置かない（public/js/app.js を要し、PR-10b の割り当ての外）。ブラウザの印刷で刷る。
  取消（c1〜c5）は PR-12 で足す。受取番号のある CANCELED はここでは状態と返金と承諾の通知だけ。
  確認中の間だけ orderStatus（public/js/app.js）が状態の JSON を読み直し、PENDING でなくなったら画面を読み直す。
  JS が動かない端末は <noscript> の meta refresh で 10 秒ごとに読み直す（§13-3）。
  この meta は本来 <head> に置く物だが、<head> は layouts.app が持ち、この PR では触らない（M3 の計画 PR-10a の割り当ての外）。
  そのため確認中の本文の中に置く（主なブラウザは body の中の meta refresh も効かせるはず・未確認）。
  試験中の帯は launched が true でない間だけ。<meta> の noindex は layouts.app が同じ条件で付ける（§9-10）。
  トークンが URL に載るので、公開の後も OrderStatusController が X-Robots-Tag: noindex を付ける。
--}}
@extends('layouts.app')
@use('App\Domain\Order\OrderStatus')
@use('App\Domain\Order\RefundStatus')
@use('App\Support\Assets')

@section('title', 'ご注文')

@section('body')
    @php
        $status = $order->status;
        $pending = $status === OrderStatus::Pending;
        $paid = $status === OrderStatus::Paid;
        $expired = $status === OrderStatus::Expired;
        $canceled = $status === OrderStatus::Canceled;
        $refund = match ($order->refund_status) {
            RefundStatus::Pending => ['label' => '返金の手続き中', 'class' => 'state--fixed'],
            RefundStatus::Succeeded => ['label' => '返金済み', 'class' => 'state--fixed'],
            RefundStatus::Failed => ['label' => '返金できていません', 'class' => 'state--alert'],
            null => null,
        };
    @endphp
    @unless ($launched)
        <p class="g-trial"><svg class="ico ico--sm" aria-hidden="true"><use href="#i-alert"/></svg>試験中（お金は動きません）</p>
    @endunless
    <header class="g-head">
        <p class="g-brand">昼タス</p>
        <h1>ご注文</h1>
        <p class="g-maker">{{ $siteName }}・{{ $kitchenName }}</p>
    </header>
    <main class="content" @if ($pending) x-data="orderStatus" data-status-url="{{ route('public.guest.order.status', ['token' => $token]) }}" data-waiting="お支払いを確かめています" data-exhausted="お支払いをまだ確かめられていません" @endif>
        @if ($pending)
            <noscript><meta http-equiv="refresh" content="10"></noscript>
            <div class="staterow"><span class="state state--open">確認中</span></div>
            <p class="g-big" role="status" x-text="message">お支払いを確かめています</p>
            <template x-if="exhausted">
                <x-button variant="outline" :href="route('public.guest.order', ['token' => $token])"><svg class="ico" aria-hidden="true"><use href="#i-undo"/></svg>もう一度確かめる</x-button>
            </template>
        @elseif ($paid)
            <div class="staterow"><span class="state state--done">支払い済み</span><span class="g-when num">{{ $paidAt }}</span></div>
            <div class="g-pickup">
                <p class="hero-label">受取番号</p>
                <div class="hero-num"><span>No.</span><b>{{ $order->receipt_no }}</b></div>
            </div>
        @elseif ($expired)
            <div class="staterow">
                <span class="state state--fixed">時間切れ</span>
                <x-tip label="時間切れのこと">決済の画面は 10 分で閉じます。お金は動いていません。</x-tip>
            </div>
            <div class="g-empty">
                <svg class="ico" aria-hidden="true"><use href="#i-clock"/></svg>
                <p class="g-big">時間切れです</p>
            </div>
        @elseif ($canceled)
            @if ($order->receipt_no === null)
                {{-- 受取番号を振る前に取り消した＝支払いが届いたが受けられなかった（締めの後・止めた店など・自動の返金） --}}
                <div class="staterow"><span class="state state--fixed">お受けできませんでした</span></div>
                <p class="g-big">お申込みはお受けできませんでした。代金は直ちにお支払いのカードに返金します</p>
            @else
                <div class="staterow"><span class="state state--fixed">取消済み</span></div>
            @endif
            <dl class="g-kv">
                <div><dt>返金</dt><dd class="num">{{ number_format($order->amount) }} 円</dd></div>
                @if ($refund !== null)
                    <div><dt>返金の状態</dt><dd><span class="state {{ $refund['class'] }}">{{ $refund['label'] }}</span></dd></div>
                @endif
            </dl>
        @endif

        @if ($pending || $paid)
            <div class="kakegami"><span class="day">{{ $serviceDate }}</span><span class="when">午前中にお届け</span></div>
            <ul class="list">
                @foreach ($lines as $line)
                    <li><span class="grow"><span class="name">{{ $line['name'] }}</span><span class="meta num">{{ number_format($line['amount']) }} 円</span></span><span class="count">{{ $line['quantity'] }}<span class="unit">食</span></span></li>
                @endforeach
            </ul>
            <p class="g-total"><span class="g-total-label">合計</span><b class="num">{{ number_format($order->amount) }}</b><span>円（税込・送料込み）</span></p>
        @endif

        @if (! $order->livemode && ! $pending && ! $expired)
            {{-- 試験の注文（livemode=false）には、承諾の通知と領収書の代わりにこの 1 行を出す（§9-10・計画 A-7） --}}
            <div class="notice notice--quiet"><svg class="ico" aria-hidden="true"><use href="#i-info"/></svg><span class="grow">試験の注文です（お金は動いていません）</span></div>
        @endif

        @if ($notice !== null || $receipt !== null)
            <link rel="stylesheet" href="{{ Assets::url('css/print.css') }}">
        @endif
        @if ($notice !== null)
            @include('g.partials.notice', ['notice' => $notice])
        @endif
        @if ($receipt !== null)
            @include('g.partials.receipt', ['receipt' => $receipt])
        @endif

        <footer class="g-foot g-noprint">
            <a href="{{ route('public.guest.legal') }}">特定商取引法に基づく表記</a>
            <a href="{{ route('public.guest.privacy') }}">プライバシー</a>
            <p>昼タス</p>
        </footer>
    </main>
@endsection
