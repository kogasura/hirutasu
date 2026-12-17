{{--
  承諾の通知（特商法 13 条・施行規則 37 条・設計書 §6-3 G-4 の (1)・D-29・見本 ref/guest-mockup の o3・c4・M3 の計画 PR-10b）。
  受ける値: $notice（App\Services\Guest\GuestOrderView の Notice の形）。PAID にした時点の値だけから作り、取り消しても書き換えない。
  試験の注文（livemode=false）には置かない（呼ぶ側が $notice を null にする・§9-10・計画 A-7）。
  法で出す文なので ⓘ に入れず、地の字で出す（D-41）。住所と電話は、表記の出し方によらず通知用の値を出す（D-29）。
  版に値が無い項目（トライアルの版の氏名・住所・電話）は行を出さない。
--}}
@use('App\Domain\Order\ReceiptNumber')
<section class="g-sec" aria-labelledby="g-notice">
    <h2 class="g-h2" id="g-notice">ご注文の承諾のお知らせ</h2>
    <p class="g-text">次のとおり、ご注文をお受けしました。</p>
    {{-- Feature テスト（Guest/OrderReceiptTest）が字の並び（空白なし）で比べる。品目の間・販売業者の名にも空白を入れない。整形の道具に折らせない --}}
    {{-- blade-formatter-disable --}}
    <dl class="g-kv">
        <div><dt>販売業者</dt><dd>@if ($notice['legalName'] !== null){{ $notice['legalName'] }}（{{ $notice['tradeName'] }}）@else{{ $notice['tradeName'] }}@endif</dd></div>
        @if ($notice['address'] !== null)
            <div><dt>住所</dt><dd>{{ $notice['address'] }}</dd></div>
        @endif
        @if ($notice['phone'] !== null)
            <div><dt>電話</dt><dd class="num">{{ $notice['phone'] }}</dd></div>
        @endif
        <div><dt>受けた代金</dt><dd class="num">{{ number_format($notice['amount']) }} 円（税込・送料込み）</dd></div>
        <div><dt>受けた日時</dt><dd class="num">{{ $notice['paidAt'] }}</dd></div>
        <div><dt>品目と数</dt><dd>@foreach ($notice['items'] as $item){{ $loop->first ? '' : '・' }}{{ $item['name'] }} {{ $item['quantity'] }} 食@endforeach</dd></div>
        <div><dt>お届け</dt><dd>{{ $notice['serviceDate'] }}の午前中・{{ $notice['siteName'] }}</dd></div>
        <div><dt>受取番号</dt><dd class="num">No.{{ ReceiptNumber::format($notice['receiptNo']) }}</dd></div>
        <div><dt>取消の方法</dt><dd>この画面の「注文を取り消す」で。{{ $notice['cancelUntil'] }} まで。代金の全額をカードに返金します</dd></div>
    </dl>
    {{-- blade-formatter-enable --}}
</section>
