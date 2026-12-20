{{--
    売り手の版を足す（設計書 §13-2・§6-1 O-12・§10-3）。今の版の値を入れておく。使い始める日の既定は今日（JST）。
    販売を始めた後（hirutasu.launched が true）は、氏名・通知用の住所と電話が必須（D-32）。
    必須でない欄にだけ「（任意）」を出す（admin-design S-22）。欄は縦に 1 列・幅 560px まで（ops.css）。
--}}
@extends('layouts.ops')

@php
    $launched = config('hirutasu.launched') === true;
    $modeError = $errors->first('address_mode');
    $modeCurrent = old('address_mode', $current?->address_mode->value);
    $modeCurrent = is_scalar($modeCurrent) ? (string) $modeCurrent : '';
@endphp

@section('title', '版を足す')
@section('heading', '版を足す')
@section('back_url', route('ops.legal.index'))
@section('back_label', '特商法の表記')

@section('content')
    <x-action-form :action="route('ops.legal.store')" submit="版を足す" class="content">
        <x-field name="legal_name" label="氏名（戸籍上）" :required="$launched" :optional="!$launched" maxlength="100" autocomplete="off" :value="$current?->legal_name" />
        <x-field name="trade_name" label="屋号" required maxlength="100" autocomplete="off" :value="$current?->trade_name" />
        <x-field name="supervisor_name" label="運営統括責任者" optional maxlength="100" autocomplete="off" :value="$current?->supervisor_name" />
        <div class="field">
            <label class="label" for="f-address_mode">住所と電話の出し方<span class="req">必須</span></label>
            <select
                class="input"
                id="f-address_mode"
                name="address_mode"
                required
                @if ($modeError !== '') aria-invalid="true" aria-describedby="f-address_mode-err" @endif>
                <option value="" @selected($modeCurrent === '')>選んでください</option>
                @foreach ($addressModes as $value => $modeLabel)
                    <option value="{{ $value }}" @selected($modeCurrent === $value)>{{ $modeLabel }}</option>
                @endforeach
            </select>
            @if ($modeError !== '')
                <p class="error" id="f-address_mode-err">＊{{ $modeError }}</p>
            @endif
        </div>
        <x-field name="notice_address" label="通知用の住所" :required="$launched" :optional="!$launched" maxlength="255" autocomplete="off" :value="$current?->notice_address" />
        <x-field name="notice_phone" label="通知用の電話" :required="$launched" :optional="!$launched" type="tel" maxlength="20" autocomplete="off" class="num" :value="$current?->notice_phone" />
        <x-field name="email" label="連絡先のメール" required type="email" maxlength="254" autocomplete="off" :value="$current?->email" />
        <x-field name="invoice_registration_no" label="登録番号" optional maxlength="14" autocomplete="off" class="num" :value="$current?->invoice_registration_no" />
        <x-field name="valid_from" label="使い始める日" required type="date" :min="$today" class="num" :value="$today" />
    </x-action-form>
@endsection
