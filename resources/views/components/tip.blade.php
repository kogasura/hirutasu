{{--
  ⓘ（補足）。開き方は details と summary の 1 つだけ（label の中の checkbox の形は使わない）。
  label は ⓘ の読み上げの名前（例: 「確定のこと」）。slot は開いたときの中身（短い文）。
  中身は ⓘ の下に重ねて開く（見た目は .tip-box と .tip-box--float）。JS は使わない。
--}}
@props(['label'])
<details {{ $attributes->class('tip') }}>
    <summary class="info"><svg class="ico" aria-hidden="true">
            <use href="#i-info" />
        </svg><span class="sr">{{ $label }}</span></summary>
    <p class="tip-box tip-box--float">{{ $slot }}</p>
</details>
