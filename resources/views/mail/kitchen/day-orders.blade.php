{{-- text のメールなので HTML の escape をしない（&amp; などが字のまま出てしまう）。HTML のメールには使わない。 --}}
{!! $kitchenName !!} 御中

{!! $serviceDate !!}分のご注文が確定しました。
お届け: {!! $serviceDate !!} 午前中

合計 {{ number_format($total) }} 食

@foreach ($items as $item)
・{!! $item['name'] !!} × {{ $item['quantity'] }}
@endforeach

@foreach ($sites as $site)
【{!! $site['name'] !!}】
{!! $site['address'] !!}
小計 {{ number_format($site['total']) }} 食
@foreach ($site['orders'] as $order)
{!! $order['receiptNumber'] !!} {!! implode('、', array_map(static fn (array $line): string => $line['name'].'×'.$line['quantity'], $order['lines'])) !!}
@endforeach

@endforeach
店の画面でも同じ数を見られます。
{!! $kitchenUrl !!}

このメールは送信専用です。

昼タス
