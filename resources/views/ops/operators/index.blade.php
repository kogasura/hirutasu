{{--
    運営者の一覧と招待（GET /ops/operators・設計書 §13-2・§11-5）。
    運営者ごとに、メール・状態（有効／招待中／止めています）・最後に招待を送った日と、操作を出す。
    招待中の人には送り直し。自分には止める操作を出さない。止める・戻すは 2 回押す。
--}}
@extends('layouts.ops')

@use('App\Domain\Time\JstDate')

@php
    $states = [
        'active' => ['label' => '有効', 'class' => 'state--done'],
        'invited' => ['label' => '招待中', 'class' => 'state--open'],
        'disabled' => ['label' => '止めています', 'class' => 'state--alert'],
    ];
@endphp

@section('title', '運営者')
@section('heading', '運営者')
@section('back_url', route('ops.home'))
@section('back_label', 'ホーム')

@section('content')
    <section aria-labelledby="operators-invite">
        <h2 class="section-label" id="operators-invite">招待する</h2>
        <x-action-form :action="route('ops.operators.store')" submit="招待を送る" notice="operator-invite" class="content">
            <x-field name="email" label="メール" type="email" required maxlength="254" inputmode="email" autocomplete="off" spellcheck="false" />
            <x-field name="display_name" label="表示名" required maxlength="50" autocomplete="off" />
        </x-action-form>
    </section>

    @foreach ($rows as $row)
        @php
            $operator = $row['operator'];
            $state = $states[$row['state']];
            $notice = 'operator-' . $operator->id;
        @endphp
        <section aria-labelledby="operator-{{ $operator->id }}">
            <h2 class="section-label" id="operator-{{ $operator->id }}">{{ $operator->email }}</h2>
            <div class="staterow">
                <span class="state {{ $state['class'] }}">{{ $state['label'] }}</span>
                @if ($row['lastInvitedAt'] !== null)
                    <span>最後の招待 <span class="num">{{ JstDate::dateOf($row['lastInvitedAt']) }}</span></span>
                @endif
            </div>
            @if ($row['state'] === 'invited')
                <x-action-form :action="route('ops.operators.resend', $operator)" submit="招待を送り直す" variant="outline" :notice="'operator-resend-' . $operator->id" />
            @endif
            @if ($row['state'] === 'disabled')
                <x-confirm-twice :action="route('ops.operators.enable', $operator)" label="戻す" confirm="もう一度押すと戻します" variant="outline" :notice="$notice" />
            @elseif ($operator->id !== $me->id)
                <x-confirm-twice :action="route('ops.operators.disable', $operator)" label="止める" confirm="もう一度押すと止めます" variant="outline" :notice="$notice" />
            @endif
        </section>
    @endforeach
@endsection
