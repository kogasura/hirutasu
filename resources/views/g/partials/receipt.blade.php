{{--
  領収書（設計書 §6-3 G-4 の (2)・D-28・D-42 の 6・見本 ref/guest-mockup の o3・M3 の計画 PR-10b）。
  受ける値: $receipt（App\Services\Guest\GuestOrderView の Receipt の形）。運営者の領収書（O-22・計画 PR-13）も同じ形で置く。
  PAID で代金を確定した注文だけに置く（D-116）。取り消した注文と、完了画面の試験の注文（livemode=false）には置かない（呼ぶ側が $receipt を null にする・D-42 の 5・計画 A-7）。
  運営者の領収書は試験の注文にも置き、呼ぶ側が $test を true で渡すと、欄の頭（見出しの上）に「試験の注文です」の印を出す（計画 A-7）。
  印は欄の中に置く。print.css は欄（.g-sec）を紙の途中で割らないので、欄が 2 枚目へ送られても印は領収書と離れない。完了画面は $test を渡さない。
  品目 × 数 × 売値・軽減の品目に「※」・率ごとの「○% 対象 ○円」・注文の番号・お支払いの日・お弁当の日・店・発行者（屋号と連絡先）。
  宛名は置かない。インボイスの登録をしていない間は、登録番号と消費税額を出さない（D-28・Q-16。登録した後の 2 行は Q-16 で足す）。
--}}
<section class="g-sec" aria-labelledby="g-receipt">
    @if ($test ?? false)
        <div class="notice notice--alert" role="note"><svg class="ico" aria-hidden="true">
                <use href="#i-alert" />
            </svg><strong class="grow">試験の注文です（お金は動いていません）</strong></div>
    @endif
    <h2 class="g-h2" id="g-receipt">領収書</h2>
    {{-- Feature テスト（Guest/OrderReceiptTest・Ops/OrderReceiptTest）が字の並び（空白なし）で比べる。軽減の「※」の前後にも空白を入れない。整形の道具に折らせない --}}
    {{-- blade-formatter-disable --}}
    <table class="g-table">
        <thead><tr><th scope="col">品目</th><th scope="col" class="r">数</th><th scope="col" class="r">売値</th><th scope="col" class="r">金額</th></tr></thead>
        <tbody>
            @foreach ($receipt['lines'] as $line)
                <tr><td>{{ $line['name'] }}@if ($line['reduced']) ※@endif</td><td class="r">{{ $line['quantity'] }}</td><td class="r">{{ number_format($line['salePrice']) }}</td><td class="r">{{ number_format($line['amount']) }}</td></tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr><th scope="row" colspan="3">合計（税込）</th><td class="r">{{ number_format($receipt['total']) }} 円</td></tr>
            @foreach ($receipt['grossByRate'] as $rate => $gross)
                <tr><th scope="row" colspan="3">{{ $rate }}% 対象</th><td class="r">{{ number_format($gross) }} 円</td></tr>
            @endforeach
        </tfoot>
    </table>
    @if ($receipt['reducedRates'] !== [])
        <p class="g-note">※ は軽減税率（{{ implode('%・', $receipt['reducedRates']) }}%）の対象</p>
    @endif
    <dl class="g-kv">
        <div><dt>注文の番号</dt><dd class="num">{{ $receipt['orderId'] }}</dd></div>
        <div><dt>お支払い</dt><dd class="num">{{ $receipt['paidDate'] }}</dd></div>
        <div><dt>お弁当の日</dt><dd class="num">{{ $receipt['serviceDate'] }}</dd></div>
        <div><dt>調理・お届け</dt><dd>{{ $receipt['kitchenName'] }}</dd></div>
        <div><dt>発行</dt><dd>{{ $receipt['issuerName'] }} {{ $receipt['issuerEmail'] }}</dd></div>
    </dl>
    {{-- blade-formatter-enable --}}
</section>
