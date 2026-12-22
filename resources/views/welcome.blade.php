{{--
  トップの画面（GET /）。案内の 1 行・お店の方の入口（ログイン・登録）・表記とプライバシー。
  登録は、config の hirutasu.kitchen_self_signup が true のときだけ出す（閉じている間は 404 なので出さない・D-101）。
  運営者の入口（/ops/login）は置かない。検索に載せない印は SearchIndexing が決める（X-Robots-Tag と <meta>・公開の後も付く）。
  リンクは route 名で書く（URL が替わっても直さずに済む）。
--}}
@extends('layouts.guest')

@section('heading', '昼タス')

@section('content')
    <p class="lead">現場の QR からご注文ください。</p>
    <section aria-labelledby="top-kitchen">
        <h2 class="section-label" id="top-kitchen">お店の方</h2>
        <x-button variant="outline" :href="route('public.kitchen.login')">ログイン</x-button>
        @if (config('hirutasu.kitchen_self_signup') === true)
            <x-button variant="text" :href="route('public.kitchen.signup')">お店の登録</x-button>
        @endif
    </section>
    <footer class="g-foot">
        <a href="{{ route('public.guest.legal') }}">特定商取引法に基づく表記</a>
        <a href="{{ route('public.guest.privacy') }}">プライバシー</a>
        <p>昼タス</p>
    </footer>
@endsection
