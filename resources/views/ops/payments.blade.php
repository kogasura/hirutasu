{{--
    決済の準備状況（GET /ops/payments・設計書 §6-1 O-13・§13-2・admin-design A-3）。
    Stripe の 3 つの env が書いてあるかを、項目の一覧（dl）に「あり」「なし」の字だけで出す。値も頭の文字も出さない（controller が bool だけを渡す）。
--}}
@extends('layouts.ops')

@section('title', '決済の準備')
@section('heading', '決済の準備')

@section('content')
    <section class="ops-sec" aria-labelledby="payments-env">
        <h2 class="section-label" id="payments-env">Stripe の設定</h2>
        <dl class="ops-dl">
            @foreach ($rows as $row)
                <div data-env="{{ $row['env'] }}">
                    <dt>{{ $row['env'] }}</dt>
                    <dd>{{ $row['present'] ? 'あり' : 'なし' }}</dd>
                </div>
            @endforeach
        </dl>
    </section>
@endsection
