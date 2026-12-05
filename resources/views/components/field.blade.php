{{--
  入力の 1 項目（DADS input-text・見本 shared.css の .field）。ラベル・入力・エラーの文を組で出す。
  エラーは検証の $errors から name で引く。あれば aria-invalid と aria-describedby を付け、項目の下に「＊」で始めて出す。
  前の入力（old）を戻す。password は戻さない。ほかの属性（autocomplete・inputmode など）はそのまま input に付く。
  tip を渡すと、ラベルの右に ⓘ（<x-tip>）を出す（tipLabel は ⓘ の読み上げの名前）。
--}}
@props(['name', 'label', 'type' => 'text', 'value' => null, 'required' => false, 'id' => null, 'tip' => null, 'tipLabel' => null])
@php
    // items[0][qty] の形の name は、検証のキー items.0.qty で引く
    $key = str_replace(['[]', '[', ']'], ['', '.', ''], $name);
    $id = $id ?? 'f-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $key);
    $errorId = $id . '-err';
    $bag = $errors ?? null;
    $message = $bag instanceof \Illuminate\Support\ViewErrorBag ? $bag->first($key) : '';
    $current = $type === 'password' ? null : old($key, $value);
    $current = is_scalar($current) ? (string) $current : null;
@endphp
<div class="field">
    {{-- 字の間に空白を入れない（入れると見た目の字の間が開く）。整形の道具に折らせない --}}
    @if ($tip !== null)
        <div class="label-row">
            {{-- blade-formatter-disable-next-line --}}
            <label class="label" for="{{ $id }}">{{ $label }}@if ($required)<span class="req">必須</span>@endif</label>
            <x-tip :label="$tipLabel ?? $label . 'のこと'">{{ $tip }}</x-tip>
        </div>
    @else
        {{-- blade-formatter-disable-next-line --}}
        <label class="label" for="{{ $id }}">{{ $label }}@if ($required)<span class="req">必須</span>@endif</label>
    @endif
    <input
        {{ $attributes->class('input') }}
        id="{{ $id }}"
        name="{{ $name }}"
        type="{{ $type }}"
        @if ($current !== null) value="{{ $current }}" @endif
        @required($required)
        @if ($message !== '') aria-invalid="true" aria-describedby="{{ $errorId }}" @endif>
    @if ($message !== '')
        <p class="error" id="{{ $errorId }}">＊{{ $message }}</p>
    @endif
</div>
