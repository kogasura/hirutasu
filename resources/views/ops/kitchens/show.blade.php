{{--
    店の詳細（設計書 §13-2・admin-design K-10〜K-18）。上から「担当現場」（partials/sites）・「お店の情報」・止める操作（partials/control）。
    お店の情報は項目の一覧（dl）: 状態（公開／非公開／停止）・店の名前・発注の知らせの宛先・電話・所在地（都道府県から）・営業時間・紹介文（改行を保つ）・
    写真（今の数と上限）・オーナー・ログインのメール・オーナーのログイン。空の欄は「なし」。見出しの横に「直す」（ops/kitchens/edit）。登録した日は出さない（K-18）。
    オーナーの氏名と電話（O-16）は「氏名と電話を見る」（POST）の返事の画面にだけ出す（$contact）。GET では出さない。
    緑のボタンは見出しの右の「現場に紐づける」（ops.kitchens.qrs.create）だけ。公開の店にだけ出す（K-12）。直した後の知らせ（KitchenController::NOTICE）は、お店の情報の下に出す。
--}}
@extends('layouts.ops')

@use('App\Domain\Geo\Prefecture')
@use('App\Http\Controllers\Ops\KitchenController')
@use('App\Services\Ops\KitchenDirectory')
@use('App\Services\Ops\OwnerLoginControl')

@php
    $shopName = KitchenDirectory::displayName($kitchen);
    $address = ($kitchen->prefecture !== null ? Prefecture::name($kitchen->prefecture) : '') . ($kitchen->address ?? '');
    $owner = OwnerLoginControl::ownerOf($kitchen);
@endphp

@section('title', $shopName)
@section('heading', $shopName)
@section('back_url', route('ops.kitchens.index'))
@section('back_label', '店の一覧')

@section('action')
    @if (KitchenDirectory::isPublished($kitchen))
        <x-button :href="route('ops.kitchens.qrs.create', $kitchen)">現場に紐づける</x-button>
    @endif
@endsection

@section('content')
    @include('ops.kitchens.partials.sites')

    <section class="ops-sec" aria-labelledby="kitchen-info">
        <div class="ops-sec__head">
            <h2 class="section-label" id="kitchen-info">お店の情報</h2>
            <x-button :href="route('ops.kitchens.edit', $kitchen)" variant="text">直す</x-button>
        </div>
        <dl class="ops-dl">
            <div>
                <dt>状態</dt>
                <dd>{{ KitchenDirectory::stateLabel($kitchen) }}</dd>
            </div>
            <div>
                <dt>店の名前</dt>
                <dd>{{ $kitchen->name !== '' ? $kitchen->name : 'なし' }}</dd>
            </div>
            <div>
                <dt>発注の知らせの宛先</dt>
                <dd>{{ $kitchen->notify_email }}</dd>
            </div>
            <div>
                <dt>電話</dt>
                <dd class="num">{{ $kitchen->phone ?? 'なし' }}</dd>
            </div>
            <div>
                <dt>所在地</dt>
                <dd>{{ $address !== '' ? $address : 'なし' }}</dd>
            </div>
            <div>
                <dt>営業時間</dt>
                <dd>{{ $kitchen->hours ?? 'なし' }}</dd>
            </div>
            <div>
                <dt>紹介文</dt>
                {{-- 改行と行頭の字下げを保つ（ops.css の .ops-pre）。字を dd の頭と終わりに詰めて書く（間の空白も見えるので） --}}
                <dd @class(['ops-pre' => $kitchen->intro !== null])>{{ $kitchen->intro ?? 'なし' }}</dd>
            </div>
            <div>
                <dt>写真</dt>
                <dd><span class="num">{{ $imageCount }}</span> 枚（上限 <span class="num">{{ $kitchen->image_quota }}</span> 枚）</dd>
            </div>
            @if ($contact === null)
                <div>
                    <dt>オーナー</dt>
                    <dd>
                        <x-action-form :action="route('ops.kitchens.owner_contact', $kitchen)" submit="氏名と電話を見る" variant="text" />
                    </dd>
                </div>
            @else
                <div>
                    <dt>オーナーの氏名</dt>
                    <dd>{{ $contact['name'] ?? 'なし' }}</dd>
                </div>
                <div>
                    <dt>オーナーの電話</dt>
                    <dd class="num">{{ $contact['phone'] ?? 'なし' }}</dd>
                </div>
            @endif
            @if ($owner !== null)
                <div>
                    <dt>ログインのメール</dt>
                    <dd>{{ $owner->email }}</dd>
                </div>
                <div>
                    <dt>オーナーのログイン</dt>
                    <dd>{{ $owner->disabled_at !== null ? '止めています' : '入れます' }}</dd>
                </div>
            @endif
        </dl>
        <x-notice :for="KitchenController::NOTICE" />
    </section>

    @include('ops.kitchens.partials.control')
@endsection
