{{--
    ユーザー管理（運営者のアカウント・GET /ops/operators・設計書 §13-2・§11-5・admin-design A-1）。見出しは「ユーザー管理」。
    表: メール（詳細へのリンク・下線は hover とフォーカスだけ）・ユーザー名（無い人は「なし」）・状態（利用中／招待中／停止中・字だけ）。id の順に 20 件ずつ（<x-ops-pager>）。絞り込みは置かない。
    名前の変更・停止・再開・招待の送り直しは詳細（ops/operators/show）で行う。表の下の「運営者を招待する」の欄はメールとユーザー名。
--}}
@extends('layouts.ops')

@use('App\Services\Ops\OperatorAdmin')

@section('title', 'ユーザー管理（運営者）')
@section('heading', 'ユーザー管理')

@section('content')
    <div class="ops-table-wrap">
        <table class="ops-table">
            <thead>
                <tr>
                    <th scope="col">メール</th>
                    <th class="ops-nowrap" scope="col">ユーザー名</th>
                    <th class="ops-nowrap" scope="col">状態</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($operators as $operator)
                    <tr>
                        <th scope="row"><a class="ops-row-link" href="{{ route('ops.operators.show', $operator) }}">{{ $operator->email }}</a></th>
                        <td>{{ $operator->display_name ?? 'なし' }}</td>
                        <td class="ops-nowrap">{{ OperatorAdmin::stateLabel($operator) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <x-ops-pager :paginator="$operators" />

    <section class="ops-sec" aria-labelledby="operators-invite">
        <h2 class="section-label" id="operators-invite">運営者を招待する</h2>
        <x-action-form :action="route('ops.operators.store')" submit="招待を送る" notice="operator-invite" class="content">
            <x-field name="email" label="メール" type="email" required maxlength="254" inputmode="email" autocomplete="off" spellcheck="false" />
            <x-field name="display_name" label="ユーザー名" required maxlength="50" autocomplete="off" />
        </x-action-form>
    </section>
@endsection
