{{-- text のメールなので HTML の escape をしない（&amp; などが字のまま出てしまう）。HTML のメールには使わない。 --}}
@if ($trial)
これは試験の注文です。お金は動いていません。

@endif
ご注文をお受けしました。

受取番号: No.{!! $receiptNumber !!}
お届け: {!! $serviceDate !!} 午前中
現場: {!! $siteName !!}
お店: {!! $kitchenName !!}

@foreach ($lines as $line)
・{!! $line['name'] !!} × {{ $line['quantity'] }}　{{ number_format($line['amount']) }} 円
@endforeach
合計 {{ number_format($amount) }} 円（税込・送料込み）

@if ($orderUrl !== null)
@if ($cancelable)
ご注文の確認と取り消しは、下のページからできます。
取り消しは {!! $cancelUntil !!} までです。
{!! $orderUrl !!}

このページを開ける人は注文を取り消せます。メールをほかの人に転送しないでください。
@else
ご注文の確認は、下のページからできます。
{!! $orderUrl !!}
@endif

@endif
このメールは送信専用です。お心当たりがないときは、削除してください。

昼タス
