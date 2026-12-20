{{--
    運営者の一覧と招待（GET /ops/operators・設計書 §13-2・§11-5・admin-design A-1）。
    表: メール・状態（有効／招待中／止めています・字だけ）・最後に招待を送った日・操作。
    招待中の人には送り直し。自分には止める操作を出さない。止める・戻すは 2 回押す。
--}}
@extends('layouts.ops')

@use('App\Domain\Time\JstDate')

@php
    $states = [
        'active' => '有効',
        'invited' => '招待中',
        'disabled' => '止めています',
    ];
@endphp

@section('title', '運営者')
@section('heading', '運営者')

@section('content')
    <div class="ops-table-wrap">
        <table class="ops-table">
            <thead>
                <tr>
                    <th scope="col">メール</th>
                    <th scope="col">状態</th>
                    <th scope="col">最後に招待した日</th>
                    <th scope="col">操作</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    @php
                        $operator = $row['operator'];
                        $notice = 'operator-' . $operator->id;
                    @endphp
                    <tr>
                        <th scope="row">{{ $operator->email }}</th>
                        <td>{{ $states[$row['state']] }}</td>
                        <td class="num">{{ $row['lastInvitedAt'] !== null ? JstDate::dateOf($row['lastInvitedAt']) : 'なし' }}</td>
                        <td>
                            <div class="ops-actions">
                                @if ($row['state'] === 'invited')
                                    <x-action-form :action="route('ops.operators.resend', $operator)" submit="招待を送り直す" variant="text" :notice="'operator-resend-' . $operator->id" />
                                @endif
                                @if ($row['state'] === 'disabled')
                                    <x-confirm-twice :action="route('ops.operators.enable', $operator)" label="戻す" confirm="もう一度押すと戻します" variant="text" :notice="$notice" />
                                @elseif ($operator->id !== $me->id)
                                    <x-confirm-twice :action="route('ops.operators.disable', $operator)" label="止める" confirm="もう一度押すと止めます" variant="text" :notice="$notice" />
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <section class="ops-sec" aria-labelledby="operators-invite">
        <h2 class="section-label" id="operators-invite">招待する</h2>
        <x-action-form :action="route('ops.operators.store')" submit="招待を送る" notice="operator-invite" class="content">
            <x-field name="email" label="メール" type="email" required maxlength="254" inputmode="email" autocomplete="off" spellcheck="false" />
            <x-field name="display_name" label="表示名" required maxlength="50" autocomplete="off" />
        </x-action-form>
    </section>
@endsection
