{{--
    運営者の、新しい端末の確認コード（GET /ops/login/code・D-105・設計書 §11-5 の 8・§13-2）。骨は layouts.ops-entry。
    パスワードが合った後だけ開ける（待ちが無ければログインの画面へ戻す）。メールアドレスは出さない。
    送り直した知らせ（flash の notice・for は login_code）は、form の下に出る。補足は ⓘ の 1 つだけ。
    いちばん下の「ログインの画面へ戻る」は POST（待ちを消す）。GET のログインの画面は、待ちがあるとここへ戻すため。
--}}
@extends('layouts.ops-entry')

@section('title', '確認コード')
@section('heading', '確認コード')

@section('content')
    <x-action-form :action="route('public.ops.login.code.store')" submit="ログイン" notice="login_code" class="content">
        <x-field name="code" label="確認コード（6 桁）" inputmode="numeric" autocomplete="one-time-code" spellcheck="false" tip-label="確認コードのこと" tip="新しい端末で入るときだけ、ログインのメールに送ります。30 分で使えなくなります。送り直しても同じコードです。届かないときは迷惑メールも見てください" />
    </x-action-form>
    <x-action-form :action="route('public.ops.login.code.resend')">
        <x-button type="submit" variant="text">コードを送り直す</x-button>
    </x-action-form>
    <div class="ops-entry__foot">
        <x-action-form :action="route('public.ops.login.code.cancel')">
            <x-button type="submit" variant="text">ログインの画面へ戻る</x-button>
        </x-action-form>
    </div>
@endsection
