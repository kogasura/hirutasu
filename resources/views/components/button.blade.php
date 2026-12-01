{{--
  ボタン（DADS button・見本 shared.css の .btn）。
  variant: fill＝主（高さ 56px・塗りは 1 画面に 1 つ）／outline＝副（48px）／text＝字のボタン（48px・「取り消す」など）。
  href を渡すと <a> で出す。auto で幅を中身に合わせる。ほかの属性はそのまま要素に付く。
--}}
@props([
    'variant' => 'fill',
    'type' => 'button',
    'href' => null,
    'auto' => false,
])
@php
    if (!in_array($variant, ['fill', 'outline', 'text'], true)) {
        throw new InvalidArgumentException("x-button の variant は fill・outline・text のどれかです: {$variant}");
    }
    if (!in_array($type, ['button', 'submit'], true)) {
        throw new InvalidArgumentException("x-button の type は button・submit のどちらかです: {$type}");
    }
    $classes = 'btn btn--' . $variant . ($auto ? ' btn--auto' : '');
@endphp
@if ($href !== null)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->class($classes) }}>{{ $slot }}</button>
@endif
