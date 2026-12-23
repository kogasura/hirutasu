{{-- 店のオーナーの、新しい端末の確認コード（GET /kitchen/login/code・D-105）。骨はログインの画面と同じ（上にロゴと見出し）。
     パスワードが合った後だけ開ける（待ちが無ければログインの画面へ戻す）。メールアドレスは出さない。
     年配の方が迷わない字にする（欄の名前で「メールに届いた数字」と言う）。補足は ⓘ の 1 つだけ。
     「ログインの画面へ戻る」は POST（待ちを消す）。GET のログインの画面は、待ちがあるとここへ戻すため。 --}}
@extends('layouts.app')

@section('title', '確認コード')

@section('body')
    <header class="appbar k-login-head">
        <img src="{{ \App\Support\Assets::url('images/logo-compact.svg') }}" alt="ひるたす" width="112" height="32">
        <h1>確認コード</h1>
    </header>
    <main class="content">
        <x-notice for="login_code" />

        <x-action-form :action="route('public.kitchen.login.code.store')" submit="ログイン" class="content">
            <x-field name="code" label="メールに届いた 6 桁の数字を入れてください" inputmode="numeric" autocomplete="one-time-code" spellcheck="false" tip-label="確認コードのこと" tip="新しい端末で入るときだけ、ログインのメールに送ります。30 分で使えなくなります。送り直しても同じコードです。届かないときは迷惑メールも見てください" />
        </x-action-form>

        <x-action-form :action="route('public.kitchen.login.code.resend')" class="k-login-code-alt">
            <x-button type="submit" variant="text">コードを送り直す</x-button>
        </x-action-form>
        <x-action-form :action="route('public.kitchen.login.code.cancel')" class="k-login-code-alt">
            <x-button type="submit" variant="text">ログインの画面へ戻る</x-button>
        </x-action-form>
    </main>
@endsection
