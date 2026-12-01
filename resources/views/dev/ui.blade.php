{{-- 見本の部品の一覧（手元だけ・GET /__ui）。目で確かめる用。押すと POST /__ui に送り、知らせを出して戻る。
     「送っています」と 2 回押す操作の 1 回目の形は、動かさずに見られるように止めた形も並べる。 --}}
@extends('layouts.guest')

@section('title', '部品の一覧')
@section('heading', '部品の一覧')

@section('content')
    <section aria-labelledby="ui-button">
        <h2 class="section-label" id="ui-button">ボタン</h2>
        <div class="content">
            <x-button>主のボタン（56px）</x-button>
            <x-button aria-disabled="true">押せない主のボタン</x-button>
            <x-button class="btn--busy" aria-busy="true">送っています</x-button>
            <x-button variant="outline" class="btn--busy" aria-busy="true">送っています</x-button>
            <x-button class="btn--armed">もう一度押すと作り終えます</x-button>
            <x-button variant="text" class="btn--armed">もう一度押すと取り消します</x-button>
            <x-button variant="outline">副のボタン（48px）</x-button>
            <x-button variant="outline" auto>幅を中身に</x-button>
            <x-button variant="text">字のボタン</x-button>
            <x-button href="/__ui" variant="outline">リンクのボタン</x-button>
        </div>
    </section>

    <section aria-labelledby="ui-state">
        <h2 class="section-label" id="ui-state">状態の点</h2>
        <div class="content">
            <span class="state">札なし</span>
            <span class="state state--open">受付中</span>
            <span class="state state--fixed">確定</span>
            <span class="state state--done">作ります</span>
            <span class="state state--alert">止められています</span>
        </div>
    </section>

    <section aria-labelledby="ui-tip">
        <h2 class="section-label" id="ui-tip">ⓘ（x-tip）</h2>
        <div class="staterow">
            <span class="state state--fixed">確定</span>
            <x-tip label="確定のこと">12:00 で締め切った数</x-tip>
        </div>
    </section>

    <section aria-labelledby="ui-action">
        <h2 class="section-label" id="ui-action">送る（x-action-form）</h2>
        <x-action-form action="/__ui" submit="この数で作ります" notice="action">
            <input type="hidden" name="demo" value="action">
        </x-action-form>
    </section>

    <section aria-labelledby="ui-toggle">
        <h2 class="section-label" id="ui-toggle">切り替え（x-toggle-form）</h2>
        <x-toggle-form action="/__ui" name="open" label="唐揚げ弁当を出す" :checked="true" notice="toggle">
            <input type="hidden" name="demo" value="toggle">
        </x-toggle-form>
    </section>

    <section aria-labelledby="ui-confirm">
        <h2 class="section-label" id="ui-confirm">2 回押す（x-confirm-twice）</h2>
        <x-confirm-twice action="/__ui" label="作り終えました" confirm="もう一度押すと作り終えます" notice="confirm">
            <input type="hidden" name="demo" value="confirm">
        </x-confirm-twice>
        <x-confirm-twice action="/__ui" label="取り消す" confirm="もう一度押すと取り消します" variant="text">
            <input type="hidden" name="demo" value="confirm">
        </x-confirm-twice>
    </section>

    <section aria-labelledby="ui-field">
        <h2 class="section-label" id="ui-field">入力（x-field）</h2>
        <x-action-form action="/__ui" submit="保存する" variant="outline" class="content">
            <input type="hidden" name="demo" value="field">
            <x-field name="shop_name" label="店の名前" required autocomplete="organization" />
            <x-field name="price" label="値段" required inputmode="numeric" autocomplete="off" />
        </x-action-form>
    </section>
@endsection
