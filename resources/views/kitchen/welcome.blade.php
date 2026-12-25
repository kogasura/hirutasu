{{--
    登録を続ける（設計書 §11-4 の 5・見本 hirutasu-vendor.html の entry-continue）。
    $token: メールのリンクの token（確かめていない）。ボタンの POST に hidden で渡す。$refused が false のときだけ。
    $refused: 使えないリンクのとき true。期限切れか使用済みかを分けずに、同じ画面を出す。
    使えないリンクの画面: 使用済みかを分けないので、いつもログインへの口を出す（登録が済んだ人が迷わない）。その下に、自分で登録する入口が開いていれば（hirutasu.kitchen_self_signup）登録へ。閉じていれば運営への連絡を 1 文で出す（D-101）。
--}}
@extends('layouts.kitchen')

@section('title', $refused ? 'このリンクは使えません' : '登録を続ける')
@section('heading', $refused ? 'このリンクは使えません' : '登録を続ける')
@section('shopname', 'ひるたす')

@section('content')
    @if ($refused)
        <p class="lead">パスワードを決めた後なら、登録は済んでいます。ログインの画面から入ってください。</p>
        <x-button :href="route('public.kitchen.login')">ログインの画面へ</x-button>
        @if (config('hirutasu.kitchen_self_signup') === true)
            <x-button variant="outline" :href="route('public.kitchen.signup')">登録をやり直す</x-button>
        @else
            <p class="lead">まだ決めていないときは、運営に連絡して、招待のメールを送り直してもらってください。</p>
        @endif
    @else
        <div>
            <div class="staterow">
                <p class="section-label">登録の段</p>
                <x-tip label="登録の段のくわしいこと">下のボタンを押すまで、登録は進みません</x-tip>
            </div>
            <ol class="list" aria-label="登録の段">
                <li>
                    <span class="num" aria-hidden="true">1</span>
                    <span class="grow name">メールを受け取る</span>
                    <span class="state state--done">済み</span>
                </li>
                <li>
                    <span class="num" aria-hidden="true">2</span>
                    <span class="grow name">パスワード</span>
                    <span class="state state--open">つぎ</span>
                </li>
                <li>
                    <span class="num" aria-hidden="true">3</span>
                    <span class="grow name">はじめの情報</span>
                </li>
                <li>
                    <span class="num" aria-hidden="true">4</span>
                    <span class="grow name">お店と弁当</span>
                </li>
            </ol>
        </div>
        <x-action-form :action="route('public.kitchen.welcome.check')" submit="登録を続ける">
            <input type="hidden" name="token" value="{{ $token }}">
        </x-action-form>
    @endif
@endsection
