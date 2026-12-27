{{-- 弁当を足す・弁当を編集する（設計書 §6-2 K-5・K-7・§13-2・見本 hirutasu-vendor.html の「弁当を直す」）。
     $item が null なら足す（POST）。頭の道は「メニュー › 弁当を足す」（D-117）。いちばん上に写真の枠（無ければ「写真を入れる」）。
       枠は隠した file の入力の label で、押すとすぐ写真を選べる。選ぶとブラウザで縮めて枠に見せるだけ（photoPreview）。
       品名と値段と上限と一緒に「保存する」で送る（写真は無くてよい）。保存すると一覧へ戻る。
     $item があれば編集する（PUT）。品目を見る画面（kitchen.menu.show）の「編集する」から開く。頭の道は「メニュー › 品名 › 編集」（品名と「やめる」は見る画面へ・D-117）。
       品名と値段と上限だけを置く。写真・出す／休み・消す口は見る画面に置く。保存すると見る画面へ戻る。誤りのときはこの画面へ戻す（MenuItemRequest）。
     1 日の上限（D-65・E-4・E-7）は 0〜DailyLimit::MAX の radio（name="daily_limit"）を縦のスクロールに並べ、まん中の緑の帯に止まった数を選ぶ
       （CSS の scroll-snap と public/js/app.js の limitPicker）。下に「上限なし」（値が空の radio）と「売り切れ（0）」（0 の radio の 2 つ目の label）。
       JS が無くても数を押せば選べる。初めの選択は今の値（足す画面は上限なし）。断って戻ったときは打った値（old）。
       上に選んでいる値を大きく出し、編集する画面ではその横に次のお弁当の日のいまの数（$nextCount・E-9）を出す。
     値段は配送料を含めた税込の値段を入れる（ⓘ で伝える・ユーザーの決定 2026-12-05）。
     税の区分の欄は置かない（飲食料品に固定。直すときは今の区分を保つ・D-56）。
     並び順の欄は置かない（一覧で動かして決める。足した品目はいちばん下・ユーザーの決定 2026-12-06）。 --}}
@extends('layouts.kitchen')

@php
    $heading = $item === null ? '弁当を足す' : '弁当を編集';
    $photoError = $errors->first('photo');
    // 0〜MAX の整数に読めない old（よその形で送られた値）は、今の値に戻す
    $sentLimit = old('daily_limit', $item?->daily_limit);
    $sentLimit = is_scalar($sentLimit) ? (string) $sentLimit : '';
    $limitMax = \App\Domain\Menu\DailyLimit::MAX;
    $limit = $sentLimit === '' ? null : (preg_match('/\A[0-9]{1,3}\z/', $sentLimit) === 1 && (int) $sentLimit <= $limitMax ? (int) $sentLimit : $item?->daily_limit);
    $limitError = $errors->first('daily_limit');
@endphp

@section('title', $heading)
@section('heading', $heading)
@section('crumbs')
    @if ($item === null)
        <x-crumbs :items="[['メニュー', route('kitchen.menu')]]" current="弁当を足す" />
    @else
        <x-crumbs :items="[['メニュー', route('kitchen.menu')], [$item->name, route('kitchen.menu.show', ['menuItem' => $item->id])]]" current="編集" />
    @endif
@endsection

@section('content')
    <x-action-form :action="$item === null ? route('kitchen.menu.store') : route('kitchen.menu.update', ['menuItem' => $item->id])" submit="保存する" :enctype="$item === null ? 'multipart/form-data' : null" class="content">
        @if ($item !== null)
            @method('PUT')
        @else
            <div class="field" x-data="photoPreview">
                <label class="menu-pic menu-pic--lg"><input class="sr" type="file" id="f-photo" name="photo" accept="image/*" x-on:change="pick" @if ($photoError !== '') aria-invalid="true" aria-describedby="f-photo-err" @endif>
                    <template x-if="chosen">
                        <img class="photo photo--lg" x-bind:src="preview" alt="選んだ写真（押すと選び直せます）">
                    </template>
                    <span class="photo photo--lg menu-pic__empty" x-show="empty"><svg class="ico" aria-hidden="true">
                            <use href="#i-camera" />
                        </svg><span x-text="emptyLabel">写真を入れる</span></span>
                </label>
                @if ($photoError !== '')
                    <p class="error" id="f-photo-err">＊{{ $photoError }}</p>
                @endif
            </div>
        @endif
        <x-field name="name" label="品名" :value="$item?->name" required autocomplete="off" />
        <x-field name="unit_price" label="値段（円・税込）" :value="$item?->unit_price" required inputmode="numeric" autocomplete="off" tip="配送料を含めた値段（税込）を入れてください" tip-label="値段のこと" />
        <fieldset class="limit" x-data="limitPicker" x-on:change="changed" data-none="上限なし" data-zero="売り切れ（0 食）" data-unit=" 食まで" @if ($limitError !== '') aria-describedby="f-daily_limit-err" @endif>
            <legend class="label">1 日の上限</legend>
            <x-tip class="limit__tip" label="上限のこと">0 で売り切れ。受付中の全部の日に効きます</x-tip>
            <p class="limit__now"><span class="limit__value" x-text="text">{{ $limit === null ? '上限なし' : ($limit === 0 ? '売り切れ（0 食）' : $limit . ' 食まで') }}</span>
                @if ($nextCount !== null)
                    <span class="limit__count">{{ $nextCount['day'] }} はいま <span class="num">{{ $nextCount['count'] }}</span> 食</span>
                @endif
            </p>
            <div class="limit__frame">
                <div class="limit__wheel" x-ref="wheel">
                    <div class="limit__list">
                        @for ($n = 0; $n <= $limitMax; $n++)
                            <label class="limit__opt"><input class="sr" type="radio" name="daily_limit" value="{{ $n }}" @if ($n === 0) id="f-daily_limit-0" @endif @checked($limit === $n)><span class="num">{{ $n }}</span></label>
                        @endfor
                    </div>
                </div>
            </div>
            <div class="limit__btns">
                <label class="limit__btn"><input class="sr" type="radio" name="daily_limit" value="" @checked($limit === null)>上限なし</label>
                <label class="limit__btn limit__btn--zero" for="f-daily_limit-0">売り切れ（0）</label>
            </div>
            @if ($limitError !== '')
                <p class="error" id="f-daily_limit-err">＊{{ $limitError }}</p>
            @endif
        </fieldset>
    </x-action-form>

    @if ($item !== null)
        <x-button variant="outline" :href="route('kitchen.menu.show', ['menuItem' => $item->id])">やめる</x-button>
    @endif
@endsection
