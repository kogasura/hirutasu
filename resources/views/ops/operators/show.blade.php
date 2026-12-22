{{--
    運営者の詳細（GET /ops/operators/{operator}）。見出しはメール。上から 知らせ・「ユーザーの情報」（メール・ユーザー名・状態の dl と、ユーザー名を変える form）・「状態」（操作）。
    ユーザー名の欄の決まりは ChecksOperatorName。検証エラーは欄の下に出す。
    状態の操作は 1 つだけ: 利用中は「停止する」、停止中は「再開する」（どちらも確かめのダイアログ・<x-confirm-dialog>）、招待中は「招待を送り直す」。
    自分は止められないので、自分の詳細には「状態」の節を出さない。
    知らせ（OperatorController::NOTICE）は、いちばん上に出す（現場の詳細と同じ）。
--}}
@extends('layouts.ops')

@use('App\Http\Controllers\Ops\OperatorController')
@use('App\Services\Ops\OperatorAdmin')

@php
    $state = OperatorAdmin::state($operator);
@endphp

@section('title', $operator->email)
@section('heading', $operator->email)
@section('back_url', route('ops.operators.index'))
@section('back_label', 'ユーザー管理')

@section('content')
    <x-notice :for="OperatorController::NOTICE" />

    <section class="ops-sec" aria-labelledby="operator-info">
        <h2 class="section-label" id="operator-info">ユーザーの情報</h2>
        <dl class="ops-dl">
            <div>
                <dt>メール</dt>
                <dd>{{ $operator->email }}</dd>
            </div>
            <div>
                <dt>ユーザー名</dt>
                <dd>{{ $operator->display_name ?? 'なし' }}</dd>
            </div>
            <div>
                <dt>状態</dt>
                <dd>{{ OperatorAdmin::stateLabel($operator) }}</dd>
            </div>
        </dl>
        <x-action-form :action="route('ops.operators.update', $operator)" submit="保存する" class="content">
            @method('PUT')
            <x-field name="display_name" label="ユーザー名" required maxlength="50" autocomplete="off" :value="$operator->display_name" />
        </x-action-form>
    </section>

    @if (!$isMe)
        <section class="ops-sec" aria-labelledby="operator-state">
            <h2 class="section-label" id="operator-state">状態</h2>
            <div class="ops-actions ops-actions--boxed">
                @if ($state === 'disabled')
                    <x-confirm-dialog :action="route('ops.operators.enable', $operator)" name="operator-enable" label="再開する" title="このアカウントを再開しますか" :target="$operator->email" message="再開すると、またログインできます。" />
                @elseif ($state === 'invited')
                    <x-action-form :action="route('ops.operators.resend', $operator)" submit="招待を送り直す" variant="outline" />
                @else
                    <x-confirm-dialog :action="route('ops.operators.disable', $operator)" name="operator-disable" label="停止する" title="このアカウントを停止しますか" :target="$operator->email" message="停止すると、ログインできなくなります。" />
                @endif
            </div>
        </section>
    @endif
@endsection
