{{--
    店の「アカウントと招待」（GET /ops/kitchen-accounts）。店のアカウント（オーナーのログイン）の一覧。見出しは店の一覧と同じ「店」、その下に切り替え（partials/kitchen-tabs）。
    表: メール（ログインのメール）・店名（店の詳細へのリンク・KitchenDirectory::displayName）・状態（利用中／停止中）・操作（停止する／再開する）。
    新しい順に 20 件ずつ（<x-ops-pager>）。表の上に絞り込み（<x-ops-filter>・メールと店名は部分一致・状態）。決まりは KitchenAccountDirectory::paginate と ListSearch。
    オーナーの氏名と電話は出さない。停止・再開は確かめのダイアログ（<x-confirm-dialog>）を出してから送り、一覧の条件（$listQuery）を付けて同じ一覧へ戻る。
    その行が戻った一覧に無い（条件から外れた・ページが寄った）ときは、知らせを表の上に出す（$strayNotice）。
    アカウントが 1 つも無いときは絞り込みを出さず「まだありません」。条件に合う物が無いときは、絞り込みを残して「条件に合うアカウントはありません」。
    その下に「招待中」の表（$invitations・まだ受け取っていない招待。無ければ出さない）と「招待する」の form。
--}}
@extends('layouts.ops')

@use('App\Domain\Time\JstDate')
@use('App\Services\Ops\KitchenDirectory')

@section('title', '店（アカウントと招待）')
@section('heading', '店')

@section('content')
    @include('ops.partials.kitchen-tabs')

    @if (!$hasAccounts)
        <p class="lead">お店のアカウントはまだありません</p>
    @else
        <x-ops-filter :action="route('ops.kitchen_accounts.index')" :filtered="$filtered">
            <x-field name="email" label="メール" autocomplete="off" spellcheck="false" :value="$filters['email']" />
            <x-field name="name" label="店名" autocomplete="off" :value="$filters['name']" />
            <div class="field">
                <label class="label" for="f-status">状態</label>
                <select class="input" id="f-status" name="status">
                    <option value="" @selected($filters['status'] === '')>すべて</option>
                    <option value="active" @selected($filters['status'] === 'active')>利用中</option>
                    <option value="disabled" @selected($filters['status'] === 'disabled')>停止中</option>
                </select>
            </div>
        </x-ops-filter>
        @if ($strayNotice !== null)
            <x-notice :for="$strayNotice" />
        @endif
        @if ($accounts->isEmpty())
            <p class="lead">条件に合うアカウントはありません</p>
        @else
            <div class="ops-table-wrap">
                <table class="ops-table">
                    <thead>
                        <tr>
                            <th scope="col">メール</th>
                            <th scope="col">店名</th>
                            <th class="ops-nowrap" scope="col">状態</th>
                            <th scope="col">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($accounts as $account)
                            @php
                                $notice = 'kitchen-account-' . $account->id;
                                $params = ['kitchenAccount' => $account->id, ...$listQuery];
                            @endphp
                            <tr>
                                <th scope="row">{{ $account->email }}</th>
                                <td>
                                    @if ($account->kitchen !== null)
                                        <a href="{{ route('ops.kitchens.show', $account->kitchen) }}">{{ KitchenDirectory::displayName($account->kitchen) }}</a>
                                    @endif
                                </td>
                                <td class="ops-nowrap">{{ $account->disabled_at !== null ? '停止中' : '利用中' }}</td>
                                <td>
                                    <div class="ops-actions ops-actions--boxed">
                                        @if ($account->disabled_at !== null)
                                            <x-confirm-dialog :action="route('ops.kitchen_accounts.enable', $params)" :name="$notice" label="再開する" title="このアカウントを再開しますか" :target="$account->email" message="再開すると、またログインできます。" :notice="$notice" />
                                        @else
                                            <x-confirm-dialog :action="route('ops.kitchen_accounts.disable', $params)" :name="$notice" label="停止する" title="このアカウントを停止しますか" :target="$account->email" message="停止すると、ログインできなくなります。" :notice="$notice" />
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ops-pager :paginator="$accounts" />
        @endif
    @endif

    <x-notice for="kitchen-invitations" />
    @if ($invitations->isNotEmpty())
        <section class="ops-sec" aria-labelledby="kitchen-invitations">
            <h2 class="section-label" id="kitchen-invitations">招待中</h2>
            <div class="ops-table-wrap">
                <table class="ops-table">
                    <thead>
                        <tr>
                            <th scope="col">メール</th>
                            <th scope="col">店名</th>
                            <th class="ops-nowrap" scope="col">状態</th>
                            <th class="ops-nowrap" scope="col">期限の日</th>
                            <th scope="col">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($invitations as $invitation)
                            <tr>
                                <th scope="row">{{ $invitation->email }}</th>
                                <td>{{ $invitation->kitchen_name ?? 'なし' }}</td>
                                <td class="ops-nowrap">{{ $invitation->expires_at->isFuture() ? '招待中' : '期限切れ' }}</td>
                                <td class="ops-nowrap num">{{ JstDate::dateOf($invitation->expires_at) }}</td>
                                <td>
                                    <div class="ops-actions ops-actions--boxed">
                                        <x-action-form :action="route('ops.kitchen_accounts.invitations.resend', $invitation)" submit="招待を送り直す" variant="outline" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="ops-sec" aria-labelledby="kitchen-invite">
        <h2 class="section-label" id="kitchen-invite">招待する</h2>
        <x-action-form :action="route('ops.kitchen_accounts.invitations.store')" submit="招待を送る" notice="kitchen-invite" class="content">
            <x-field name="invite_email" label="メール" type="email" required maxlength="254" inputmode="email" autocomplete="off" spellcheck="false" />
            <x-field name="invite_name" label="店名" optional maxlength="50" autocomplete="off" />
        </x-action-form>
    </section>
@endsection
