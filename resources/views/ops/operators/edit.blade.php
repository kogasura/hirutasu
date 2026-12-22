{{--
    運営者のユーザー名を変える（GET /ops/operators/{operator}/edit）。メールは字で見せるだけ。欄はユーザー名の 1 つ（決まりは ChecksOperatorName）。
    保存する（PUT）と一覧へ戻る（PRG）。送るボタンの横に「戻る」（一覧へ）。
--}}
@extends('layouts.ops')

@section('title', '名前を変更')
@section('heading', '名前を変更')
@section('back_url', route('ops.operators.index'))
@section('back_label', 'ユーザー管理')

@section('content')
    <x-action-form :action="route('ops.operators.update', $operator)" submit="保存する" class="content">
        @method('PUT')
        <dl class="ops-dl ops-dl--narrow">
            <div>
                <dt>メール</dt>
                <dd>{{ $operator->email }}</dd>
            </div>
        </dl>
        <x-field name="display_name" label="ユーザー名" required maxlength="50" autocomplete="off" :value="$operator->display_name" />
        <x-slot:beside>
            <x-button :href="route('ops.operators.index')" variant="text">戻る</x-button>
        </x-slot:beside>
    </x-action-form>
@endsection
