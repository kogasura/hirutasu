{{--
  2 回押させる操作（K-11）。1 回目は送らずに字を confirm に替え、4 秒のうちにもう一度押すと送る。4 秒で元に戻る。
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
        <x-button type="submit" :variant="$variant" x-on:click="press" x-bind:aria-disabled="busy"><span x-text="text">{{ $label }}</span></x-button>
        <span class="sr" role="status" aria-live="polite" x-text="announce"></span>
    </div>
</x-action-form>
