{{--
  その場で保存する切り替え（出す／休み・見本 shared.css の .toggle）。切り替えたらすぐ POST する（PRG）。
  送る値: 入っていれば name=1、外れていれば name=0。
  JS が読めないときは「保存する」のボタンが出て、それで送る（JS が動くと隠れる）。
  requestSubmit の無いブラウザでは、JS がこの隠れたボタンを押して送る（data-submit-fallback）。
  知らせと「取り消す」は <x-action-form> と同じ（notice の名前で flash を出す）。slot には hidden の入力だけを置く。
--}}
@props([
    'action',
    'name',
    'label',
    'checked' => false,
    'on' => '出す',
    'off' => '休み',
    'notice' => null,
])
<x-action-form :action="$action" :notice="$notice" {{ $attributes }}>
    {{ $slot }}
    <input type="hidden" name="{{ $name }}" value="0">
    <label class="toggle">
        <input type="checkbox" name="{{ $name }}" value="1" @checked($checked) aria-label="{{ $label }}" x-on:change="autosave">
        <span class="track" aria-hidden="true"></span>
        <span class="on" aria-hidden="true">{{ $on }}</span>
        <span class="off" aria-hidden="true">{{ $off }}</span>
    </label>
    <x-button type="submit" variant="outline" auto x-show="fallback" data-submit-fallback>保存する</x-button>
</x-action-form>
