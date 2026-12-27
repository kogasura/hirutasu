{{--
  今いる場所までの道（パンくず・D-117）。弁当屋のログイン後の、下のナビより奥の画面の頭に出す（layouts.guest の @section('crumbs')）。
  items は上の階層を上から順に並べた [字, URL] の組。いちばん上は下のナビの 4 つ（今日・明日・メニュー・お店）のどれか。押すとその画面へ戻る。
  current は今の画面の字（押せない・aria-current="page"）。間の「›」は CSS が出す。長い字は 1 行のまま「…」で切る。
--}}
@props(['items', 'current'])
<nav {{ $attributes->class('crumbs') }} aria-label="今いる場所">
    <ol>
        @foreach ($items as [$label, $url])
            <li><a href="{{ $url }}">{{ $label }}</a></li>
        @endforeach
        <li aria-current="page"><span>{{ $current }}</span></li>
    </ol>
</nav>
