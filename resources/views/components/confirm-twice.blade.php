{{--
  2 回押させる操作（K-11）。1 回目は送らずに字を confirm（「もう一度押すと〜します」）に替え、枠を太くし（btn--armed）、
  role="status" で読み上げる。4 秒のうちにもう一度押すと送る。4 秒で元に戻る。
  字が替わっても幅は変えない（替わる字を全部重ねて置き、いちばん長い字の幅を取る）。
  動きは public/js/app.js の confirmTwice。JS が読めないときは 1 回で送る。
  form・CSRF・送っている間の止め・知らせは <x-action-form> と同じ。slot には hidden の入力だけを置く。
--}}
@props([
    'action',
    'label',
    'confirm',
    'variant' => 'fill',
    'notice' => null,
])
<x-action-form :action="$action" :notice="$notice" {{ $attributes }}>
    {{ $slot }}
    <div x-data="confirmTwice" data-label="{{ $label }}" data-confirm="{{ $confirm }}">
        <x-button type="submit" :variant="$variant" x-on:click="press" x-bind:aria-busy="busy" x-bind:class="stateClass"><span class="btn__label"><span x-text="text">{{ $label }}</span><span class="btn__sizer" aria-hidden="true">{{ $confirm }}</span><span class="btn__sizer" aria-hidden="true">送っています</span></span></x-button>
        <span class="sr" role="status" aria-live="polite" x-text="announce"></span>
    </div>
</x-action-form>
