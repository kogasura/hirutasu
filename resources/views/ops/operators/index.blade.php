{{--
    ユーザー管理の「運営者」（GET /ops/operators・設計書 §13-2・§11-5・admin-design A-1）。見出しは「ユーザー管理」、その下に切り替え（partials/user-tabs）。
    表: メール・ユーザー名（無い人は「なし」）・状態（利用中／招待中／停止中・字だけ）・操作。id の順に 20 件ずつ（<x-ops-pager>）。絞り込みは置かない。
    操作は枠のある小さいボタン。どの人にも「名前を変更」。招待中の人には「招待を送り直す」。停止中の人には「再開する」。再開は確かめのダイアログ（<x-confirm-dialog>）を出してから送る。
    「停止する」は今は出さない（ユーザーの決定 2026-12-22・route は残してある）。招待の欄はメールとユーザー名。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\OperatorAdmin')

@php
    $states = [
        'active' => '利用中',
        'invited' => '招待中',
        'disabled' => '停止中',
    ];
@endphp

@section('title', 'ユーザー管理（運営者）')
@section('heading', 'ユーザー管理')

@section('content')
    @include('ops.partials.user-tabs')

    <div class="ops-table-wrap">
        <table class="ops-table">
            <thead>
                <tr>
                    <th scope="col">メール</th>
                    <th class="ops-nowrap" scope="col">ユーザー名</th>
                    <th class="ops-nowrap" scope="col">状態</th>
                    <th scope="col">操作</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($operators as $operator)
                    @php
                        $state = OperatorAdmin::state($operator);
                        $notice = 'operator-' . $operator->id;
                    @endphp
                    <tr>
                        <th scope="row">{{ $operator->email }}</th>
                        <td>{{ $operator->display_name ?? 'なし' }}</td>
                        <td class="ops-nowrap">{{ $states[$state] }}</td>
                        <td>
                            <div class="ops-actions ops-actions--boxed">
                                <x-button :href="route('ops.operators.edit', $operator)" variant="outline">名前を変更</x-button>
                                @if ($state === 'invited')
                                    <x-action-form :action="route('ops.operators.resend', $operator)" submit="招待を送り直す" variant="outline" :notice="'operator-resend-' . $operator->id" />
                                @endif
                                @if ($state === 'disabled')
                                    <x-confirm-dialog :action="route('ops.operators.enable', $operator)" :name="$notice" label="再開する" title="このアカウントを再開しますか" :target="$operator->email" message="再開すると、またログインできます。" />
                                @endif
                                <x-notice :for="$notice" />
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <x-ops-pager :paginator="$operators" />

    <section class="ops-sec" aria-labelledby="operators-invite">
        <h2 class="section-label" id="operators-invite">招待する</h2>
        <x-action-form :action="route('ops.operators.store')" submit="招待を送る" notice="operator-invite" class="content">
            <x-field name="email" label="メール" type="email" required maxlength="254" inputmode="email" autocomplete="off" spellcheck="false" />
            <x-field name="display_name" label="ユーザー名" required maxlength="50" autocomplete="off" />
        </x-action-form>
    </section>
@endsection
