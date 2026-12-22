{{--
  店の登録で同意する文（設計書 §6-2 K-1・§12-2）。版は config/hirutasu.php の consent.kitchen_version。
  文を変えたら版を替える。文の中身は M6 の前に専門家の答えで直す（設計書 §17・D-32）。
  戻るは、自分で登録する入口が開いているとき（hirutasu.kitchen_self_signup）だけ出す。閉じている間は登録の画面が 404 になる（D-101）。
--}}
@extends('layouts.guest')

@section('title', '利用の取り決めとプライバシー')
@section('heading', '利用の取り決めとプライバシー')
@if (config('hirutasu.kitchen_self_signup') === true)
    @section('back_url', route('public.kitchen.signup'))
    @section('back_label', 'お店の登録')
@endif

@section('content')
    <ul class="list">
        <li>
            <div class="grow">
                <span class="name">お店との取引の取り決めは、別に紙か PDF で結びます。</span>
            </div>
        </li>
        <li>
            <div class="grow">
                <span class="name">酒類は出せません。</span>
            </div>
        </li>
        <li>
            <div class="grow">
                <span class="name">登録とお知らせのメールは、Resend（米国の会社）を通して送ります。宛先のメールが Resend に渡ります。</span>
            </div>
        </li>
        <li>
            <div class="grow">
                <span class="name">オーナーの氏名と電話は、暗号にして持ちます。</span>
            </div>
        </li>
    </ul>
    <p class="lead">版 <span class="num">{{ $version }}</span></p>
@endsection
