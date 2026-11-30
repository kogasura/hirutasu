{{--
    決済の準備状況（GET /ops/payments・設計書 §6-1 O-13・§13-2）。
    Stripe の 3 つの env が書いてあるかを「あり」「なし」で出す。値も頭の文字も出さない（controller が bool だけを渡す）。
--}}
@extends('layouts.ops')

@section('title', '決済の準備')
@section('heading', '決済の準備')
@section('back_url', route('ops.home'))
@section('back_label', 'ホーム')

@section('content')
    <section aria-labelledby="payments-env">
        <h2 class="section-label" id="payments-env">Stripe の設定</h2>
        <ul class="list">
            @foreach ($rows as $row)
                <li data-env="{{ $row['env'] }}">
                    <span class="grow"><span class="name">{{ $row['env'] }}</span></span>
                    @if ($row['present'])
                        <span class="state state--done">あり</span>
                    @else
                        <span class="state state--alert">なし</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
@endsection
