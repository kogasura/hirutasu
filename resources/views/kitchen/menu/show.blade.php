{{-- 品目を見る画面（設計書 §6-2 K-5・K-7・§13-2・見本 hirutasu-vendor.html の「弁当を直す」）。一覧の行から開く。戻るは一覧。
     いちばん上に写真の枠（無ければ「写真を入れる」）。枠は隠した file の入力の label で、押すとすぐ写真を選べる（ユーザーの決定 2026-12-07）。
       選ぶとブラウザで縮めて、そのまま送る（public/js/app.js の photoPicker・写真だけの form）。JS が無いときは「写真を保存する」で送る。
       知らせと断る文は枠の下に出す。運営が止めた写真と、配らない店（止めた店・差し戻し）の写真は、そのことだけを出す。
     品名と値段と 1 日の上限は表で見せるだけ。直すのは「編集する」から開く編集する画面（kitchen.menu.edit）。保存するとここへ戻り、表の上に「保存しました」を出す。
       上限は「20 食まで」「売り切れ」「上限なし」。下に小さく、次のお弁当の日のいまの数（$nextCount・無ければ出さない・E-9）。
     表の下に品目の出す／休み（<x-toggle-form>・Q-43）。切り替えるとすぐ送り、この画面に戻って知らせを出す（一覧からは外した・D-60）。
     消す口（写真を消す・この弁当を消す・2 回押す・soft delete）は押しまちがえないように、いちばん下の「ほかの操作」を開いたときだけ出す（ユーザーの決定 2026-12-05）。 --}}
@extends('layouts.kitchen')

@php($photoError = $errors->first('photo'))

@section('title', '弁当を直す')
@section('heading', '弁当を直す')
@section('back_url', route('kitchen.menu'))
@section('back_label', 'メニュー')

@section('content')
    <x-action-form :action="route('kitchen.menu.photo.store', ['menuItem' => $item->id])" notice="menu-photo" enctype="multipart/form-data">
        <div class="field" x-data="photoPicker">
            <label class="menu-pic menu-pic--lg"><input class="sr" type="file" id="f-photo" name="photo" accept="image/*" required x-on:change="pick" @if ($photoError !== '') aria-invalid="true" aria-describedby="f-photo-err" @endif>
                @if ($photoUrl !== null)
                    <img class="photo photo--lg" src="{{ $photoUrl }}" alt="写真を替える">
                @else
                    <span class="photo photo--lg menu-pic__empty"><svg class="ico" aria-hidden="true">
                            <use href="#i-camera" />
                        </svg>{{ $image === null ? '写真を入れる' : '写真を替える' }}</span>
                @endif
            </label>
            @if ($image !== null && $image->disabled_at !== null)
                <p class="lead">この写真は止めています</p>
            @elseif ($image !== null && !$served)
                <p class="lead">いまは配っていません</p>
            @endif
            @if ($photoError !== '')
                <p class="error" id="f-photo-err">＊{{ $photoError }}</p>
            @endif
        </div>
        <x-button type="submit" variant="outline" x-show="fallback" data-submit-fallback>写真を保存する</x-button>
    </x-action-form>

    <x-notice for="menu-item" />
    <ul class="list">
        <li><span class="grow name">品名</span><span class="name">{{ $item->name }}</span></li>
        <li><span class="grow name">値段</span><span class="name"><span class="num">{{ number_format($item->unit_price) }}</span> 円</span></li>
        <li><span class="grow name">1 日の上限</span><span class="limit__shown"><span class="name">{{ $item->daily_limit === null ? '上限なし' : ($item->daily_limit === 0 ? '売り切れ' : $item->daily_limit . ' 食まで') }}</span>
                @if ($nextCount !== null)
                    <span class="meta">{{ $nextCount['day'] }} はいま <span class="num">{{ $nextCount['count'] }}</span> 食</span>
                @endif
            </span></li>
    </ul>
    <x-button variant="outline" :href="route('kitchen.menu.edit', ['menuItem' => $item->id])"><span class="sr">{{ $item->name }}を</span>編集する</x-button>

    <x-toggle-form :action="route('kitchen.menu.rest', ['menuItem' => $item->id])" name="serve" :label="$item->name . 'を出す'" :checked="!$item->is_resting" :notice="'menu-serve-' . $item->id" />
    <details class="menu-more">
        <summary>ほかの操作<svg class="ico ico--sm" aria-hidden="true">
                <use href="#i-chevron" />
            </svg></summary>
        @if ($removable)
            <x-confirm-twice :action="route('kitchen.menu.photo.destroy', ['menuItem' => $item->id])" label="写真を消す" confirm="もう一度押すと消します" variant="outline">
                @method('DELETE')
            </x-confirm-twice>
        @endif
        <x-confirm-twice :action="route('kitchen.menu.destroy', ['menuItem' => $item->id])" label="この弁当を消す" confirm="もう一度押すと消します" variant="outline">
            @method('DELETE')
        </x-confirm-twice>
    </details>
@endsection
