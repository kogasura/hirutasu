{{--
  注文者の完了画面（G-02・/g/order/<完了画面のトークン>・設計書 §13-2・§6-3 G-4・見本 ref/guest-mockup の o1〜o7）。
  状態の部分（M3 の計画 PR-10a）: 確認中（o1・o2）・支払い済み（o3 の受取番号と中身・代金の確定の前は「ご注文済み」）・試験の注文（o4・計画 A-7）・時間切れ（o5）・
  受け付けられなかった支払い（o6・受取番号の無い CANCELED）。
  承諾の通知と領収書（PR-10b）: g/partials の 2 つの部品を置く。出すかは GuestOrderView が決め、出さないときは $notice・$receipt が null。
  承諾の通知は受取番号のある注文（取り消した後も残す・c4）、領収書は PAID で代金を確定した注文だけ（D-116）。試験の注文はどちらも出さない（§9-10・A-7）。
  時間切れ（o5）と受け付けられなかった支払い（o6）に「メニューへ戻る」は置かない（注文は QR のトークンをハッシュでしか持たず、
  メニューの URL を組めない・ユーザーの決定 2026-11-30）。
  印刷（o7・G-4 の (5)）: public/css/print.css を本文の中の link で読み（QR の札と同じ読み方・layouts は変えない）、
  印刷では g-noprint の物（下のリンク）を消す。印刷のボタンは置かない（public/js/app.js を要し、PR-10b の割り当ての外）。ブラウザの印刷で刷る。
  取消（G-03・見本 c1〜c5・M3 の計画 PR-12）: 支払い済みの中身の下に「取消」の欄。期限の内（$cancelable・OrderCancellation::allows）は
  <x-confirm-twice>（枠のボタン・1 回目で字を替え、2 回目で POST・c1・c2）、期限を過ぎたらボタンを出さず期限を過ぎた文（c3）。
  試験の注文はお金が動かないので「返金します」を書かない（見本 o4）。押した後は PRG でこの画面に戻り、知らせを上に 1 回出す。
  受取番号のある CANCELED（受けた後の取消・c4・c5）は、受取番号の見せ場と領収書を消し、「取消と返金」の欄と承諾の通知を出す。
  仮押さえを解除する取消（RELEASING・RELEASED・D-116）は、返金の字の代わりに「代金はいただきません」を出す。
  返金が FAILED なら、知らせてもらう先（注文の売り手の版の連絡先のメール・$refundContact）を出す（c5）。
  取り消した時刻の列は orders に無いので、見本の「取り消した」の行と状態の行の時刻は出さない。
  欄の形（g-sec・g-h2・g-text・g-noprint）は public/css/print.css が持つので、取消の欄を出すときも print.css を読む。
  確認中の間だけ orderStatus（public/js/order.js）が状態の JSON を読み直し、PENDING でなくなったら画面を読み直す。
  JS が動かない端末は <noscript> の meta refresh で 10 秒ごとに読み直す（§13-3）。
  この meta は本来 <head> に置く物だが、<head> は layouts.app が持ち、この PR では触らない（M3 の計画 PR-10a の割り当ての外）。
  そのため確認中の本文の中に置く（主なブラウザは body の中の meta refresh も効かせるはず・未確認）。
  試験中の帯は launched が true でない間だけ。<meta> の noindex は layouts.app が公開の前も後も付ける（SearchIndexing・§9-10）。
  トークンが URL に載るので、公開の後も OrderStatusController が X-Robots-Tag: noindex を付ける。
--}}
@extends('layouts.app')
@use('App\Domain\Order\CaptureStatus')
@use('App\Domain\Order\OrderStatus')
@use('App\Domain\Order\RefundStatus')
@use('App\Http\Controllers\Guest\OrderCancelController')
@use('App\Support\Assets')

@section('title', 'ご注文')

@section('body')
    @php
        $status = $order->status;
        $pending = $status === OrderStatus::Pending;
        $paid = $status === OrderStatus::Paid;
        $expired = $status === OrderStatus::Expired;
        $canceled = $status === OrderStatus::Canceled;
        $captured = $order->capture_status === CaptureStatus::Captured;
        $released = in_array($order->capture_status, [CaptureStatus::Releasing, CaptureStatus::Released], true);
        $refund = match ($order->refund_status) {
            RefundStatus::Pending => ['label' => '返金の手続き中', 'class' => 'state--fixed'],
            RefundStatus::Succeeded => ['label' => '返金済み', 'class' => 'state--fixed'],
            RefundStatus::Failed => ['label' => '返金できていません', 'class' => 'state--alert'],
            null => null,
        };
    @endphp
    @unless ($launched)
        <p class="g-trial"><svg class="ico ico--sm" aria-hidden="true">
                <use href="#i-alert" />
            </svg>試験中（お金は動きません）</p>
    @endunless
    <header class="g-head">
        <p class="g-brand">ひるたす</p>
        <h1>ご注文</h1>
        <p class="g-maker">{{ $siteName }}・{{ $kitchenName }}</p>
    </header>
    @php
        $canceledAfterPaid = $canceled && $order->receipt_no !== null;
    @endphp
    <main class="content" @if ($pending) x-data="orderStatus" data-status-url="{{ route('public.guest.order.status', ['token' => $token]) }}" data-waiting="お支払いを確かめています" data-exhausted="お支払いをまだ確かめられていません" @endif>
        @include('kitchen.partials.flash-notice', ['for' => OrderCancelController::NOTICE])
        @if ($pending)
            {{-- Feature テスト（Guest/OrderStatusTest）が字の並びで比べる。整形の道具に折らせない --}}
            {{-- blade-formatter-disable-next-line --}}
            <noscript><meta http-equiv="refresh" content="10"></noscript>
            <div class="staterow"><span class="state state--open">確認中</span></div>
            <p class="g-big" role="status" x-text="message">お支払いを確かめています</p>
            <template x-if="exhausted">
                <x-button variant="outline" :href="route('public.guest.order', ['token' => $token])"><svg class="ico" aria-hidden="true">
                        <use href="#i-undo" />
                    </svg>もう一度確かめる</x-button>
            </template>
        @elseif ($paid)
            <div class="staterow"><span class="state state--done">{{ $captured ? '支払い済み' : 'ご注文済み' }}</span><span class="g-when num">{{ $paidAt }}</span></div>
            @if ($order->capture_status === CaptureStatus::Authorized && $order->livemode)
                <p class="g-text">代金は、受付の締切の後に確定します</p>
            @endif
            <div class="g-pickup">
                <p class="hero-label">受取番号</p>
                <div class="hero-num"><b>{{ $order->receiptNumber() }}</b></div>
            </div>
        @elseif ($expired)
            <div class="staterow">
                <span class="state state--fixed">時間切れ</span>
                <x-tip label="時間切れのこと">決済の画面は 10 分で閉じます。お金は動いていません。</x-tip>
            </div>
            <div class="g-empty">
                <svg class="ico" aria-hidden="true">
                    <use href="#i-clock" />
                </svg>
                <p class="g-big">時間切れです</p>
            </div>
        @elseif ($canceledAfterPaid && $released)
            {{-- 仮押さえを解除する取消（D-116）。お金は動いていないので、返金の字を出さない --}}
            <div class="staterow"><span class="state state--fixed">取消済み</span></div>
            <p class="g-big">取り消しました。代金はいただきません。</p>
            <p class="g-text">カードの利用枠に戻るまで、数日かかることがあります。</p>
        @elseif ($canceledAfterPaid)
            {{-- 受けた後に取り消した（注文者の取消・一括返金）。受取番号の見せ場と領収書は出さない（D-42 の 5） --}}
            <div class="staterow"><span class="state state--fixed">取消済み</span></div>
            <section class="g-sec" aria-labelledby="g-refund">
                <h2 class="g-h2" id="g-refund">取消と返金</h2>
                {{-- Feature テスト（Guest/OrderCancelTest など）が字の並び（空白なし）で比べる。整形の道具に折らせない --}}
                {{-- blade-formatter-disable --}}
                <dl class="g-kv">
                    <div><dt>返金</dt><dd class="num">{{ number_format($order->amount) }} 円（全額）</dd></div>
                    @if ($refund !== null)
                        <div><dt>返金の状態</dt><dd><span class="state {{ $refund['class'] }}">{{ $refund['label'] }}</span></dd></div>
                    @endif
                </dl>
                {{-- blade-formatter-enable --}}
                @if ($refundContact !== null)
                    <p class="g-text">お手数ですが、{{ $refundContact }} へこの画面の受取番号（{{ $order->receiptNumber() }}）をお知らせください。運営から返金します。</p>
                @endif
            </section>
        @elseif ($canceled && $released)
            {{-- 支払いが届いたが受けられず、仮押さえを解除する（締めの後・止めた店など・D-116） --}}
            <div class="staterow"><span class="state state--fixed">お受けできませんでした</span></div>
            <p class="g-big">お申込みはお受けできませんでした。代金はいただきません。</p>
            <p class="g-text">カードの利用枠に戻るまで、数日かかることがあります。</p>
        @elseif ($canceled)
            {{-- 受取番号を振る前に取り消した＝支払いが届いたが受けられなかった（締めの後・止めた店など・自動の返金） --}}
            <div class="staterow"><span class="state state--fixed">お受けできませんでした</span></div>
            <p class="g-big">お申込みはお受けできませんでした。代金は直ちにお支払いのカードに返金します</p>
            {{-- Feature テスト（Guest/OrderCancelTest など）が字の並び（空白なし）で比べる。整形の道具に折らせない --}}
            {{-- blade-formatter-disable --}}
            <dl class="g-kv">
                <div><dt>返金</dt><dd class="num">{{ number_format($order->amount) }} 円</dd></div>
                @if ($refund !== null)
                    <div><dt>返金の状態</dt><dd><span class="state {{ $refund['class'] }}">{{ $refund['label'] }}</span></dd></div>
                @endif
            </dl>
            {{-- blade-formatter-enable --}}
        @endif

        @if ($pending || $paid)
            <section class="k-day" aria-labelledby="g-day">
                <div class="k-day__top">
                    <div>
                        <h2 class="k-day__when" id="g-day">午前中にお届け</h2>
                        <p class="k-day__date">{{ $serviceDate }}</p>
                    </div>
                </div>
            </section>
            <ul class="list">
                @foreach ($lines as $line)
                    <li><span class="grow"><span class="name">{{ $line['name'] }}</span><span class="meta num">{{ number_format($line['amount']) }} 円</span></span><span class="count">{{ $line['quantity'] }}<span class="unit">食</span></span></li>
                @endforeach
            </ul>
            <p class="g-total"><span class="g-total-label">合計</span><b class="num">{{ number_format($order->amount) }}</b><span>円（税込・送料込み）</span></p>
        @endif

        @if (!$order->livemode && !$pending && !$expired)
            {{-- 試験の注文（livemode=false）には、承諾の通知と領収書の代わりにこの 1 行を出す（§9-10・計画 A-7） --}}
            <div class="notice notice--quiet"><svg class="ico" aria-hidden="true">
                    <use href="#i-info" />
                </svg><span class="grow">試験の注文です（お金は動いていません）</span></div>
        @endif

        @if ($paid)
            <section class="g-sec g-noprint" aria-labelledby="g-cancel">
                <h2 class="section-label" id="g-cancel">取消</h2>
                @if ($cancelable)
                    {{-- 「まで」と「。」の間に空白を入れない（整形の道具は @if を別の行に分ける） --}}
                    {{-- blade-formatter-disable-next-line --}}
                    <p class="g-text"><b class="num">{{ $cancelUntil }}</b> まで@if ($order->livemode)。{{ $refundsOnCancel ? '代金の全額をカードに返金します' : '取り消すと、代金はいただきません' }}@endif</p>
                    <x-confirm-twice :action="route('public.guest.order.cancel', ['token' => $token])" label="注文を取り消す" confirm="もう一度押すと取り消します" variant="outline" />
                @else
                    <p class="g-text">取消の期限（<b class="num">{{ $cancelUntil }}</b>）を過ぎました</p>
                @endif
            </section>
        @endif

        {{-- 承諾の通知（受取番号のある注文）と領収書（PAID）は、どちらもこの 2 つの場合の内（表の CHECK: 受取番号があれば PAID か CANCELED）。解除の文（g-text）の形も print.css が持つ --}}
        @if ($paid || $canceledAfterPaid || $released)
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
            <p>ひるたす</p>
        </footer>
    </main>
@endsection
